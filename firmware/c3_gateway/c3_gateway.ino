/*
  PanicHat - C3 gateway  (Wi-Fi host + LoRa + tiny HTTP API)

  What this does
    - Creates its own Wi-Fi network (SSID "PanicHat"). The S3 hardhat joins it.
    - Talks to the S3 over Wi-Fi (UDP, primary) AND over LoRa (backup) (RA-01). Same text messages on both.
    - Remembers the last hat status and the last alert events.
    - Serves a small HTTP API on http://192.168.4.1 that the website pulls from.

  Board:     ESP32-C3 SuperMini  (Tools > USB CDC On Boot = Enabled)
  Core:      Arduino-ESP32 3.x
  Library:   "LoRa" by Sandeep Mistry (Library Manager)

  RA-01 wiring (confirmed in the handoff):
    VCC 3V3 | GND GND | SCK GPIO4 | MISO GPIO5 | MOSI GPIO6 | NSS GPIO7 | RESET GPIO3 | DIO0 GPIO2

  Messages  (text, fields split by '|')
    hat -> C3 : <hatId>|HB|<ctr>|<battery%>     heartbeat   (battery -1 = unknown)
                <hatId>|SOS|<ctr>               SOS button
                <hatId>|FALL|<ctr>              fall alert
                <hatId>|CANCEL|<ctr>            worker says "I'm OK"
                <hatId>|POS|<ctr>|<lat>|<lon>   GPS position ("-" = no fix)
                <hatId>|PTT|<ctr>|<1 or 0>      push-to-talk pressed / released
                SOS and FALL also carry |<lat>|<lon>, and FALL a final |<peak g>
    C3 -> hat : SUP|ACK|<ctr>                   "got it" for the matching message
                SUP|BUZZ                        vibrate the hat
                SUP|ACKED                       a supervisor acknowledged your alert
                SUP|PING                        hat answers with a heartbeat right away

  HTTP API
    GET /                      human-readable status page (for debugging)
    GET /api/events?after=N    JSON: hat status + alert events with id > N
    GET /api/cmd?c=BUZZ        send BUZZ | ACKED | PING | CAL to the hat

  Status: written for the PoC, not yet tested on hardware. Test one part at a time.
*/
#include <WiFi.h>
#include <WiFiUdp.h>
#include <WebServer.h>
#include <SPI.h>
#include <LoRa.h>

// ---------------- settings ----------------
static const char*    AP_SSID     = "PanicHat";
static const char*    AP_PASS     = "panichat1";   // 8+ characters
static const uint8_t  AP_CHANNEL  = 1;
static const uint16_t UDP_PORT    = 4210;          // C3 listens here
static const uint16_t HAT_PORT    = 4211;          // hat listens here for replies/commands
static const uint32_t WIFI_FRESH_MS = 20000;       // hat counts as "on Wi-Fi" if heard within this time

// LoRa (same settings as the working tests: 433 MHz, SF7, 125 kHz, CR 4/5, CRC on)
#define LORA_SCK   4
#define LORA_MISO  5
#define LORA_MOSI  6
#define LORA_NSS   7
#define LORA_RST   3
#define LORA_DIO0  2
static const long LORA_FREQ = 433E6;

// ---------------- state ----------------
WiFiUDP   udp;
WebServer server(80);
bool      loraOk = false;
uint32_t  bootId = 0;

struct Hat {
  bool     seen = false;
  char     id[20] = "";
  uint32_t lastMs = 0;
  int      batt = -1;
  char     via[8] = "";
  int      rssi = 0;               // RSSI of the last LoRa packet
  float    snr = 0;
  IPAddress ip;                    // last known Wi-Fi address
  uint32_t lastWifiMs = 0;         // 0 = never heard on that link
  uint32_t lastLoraMs = 0;
  bool     hasFix = false;
  double   lat = 0, lon = 0;
  uint32_t fixMs = 0;
  bool     ptt = false;
} hat;

struct Ev {
  uint32_t id;
  uint32_t ms;
  char     type[8];
  char     hat[20];
  uint32_t ctr;
  char     via[8];
  int      rssi;
  bool     hasPos;
  double   lat, lon;
  float    g;                      // peak impact for FALL, 0 = none
};
static const int EV_MAX = 40;
Ev       evs[EV_MAX];
uint32_t nextEvId = 1;

static const int SEEN_MAX = 8;
uint32_t seenCtr[SEEN_MAX];
int      seenPos = 0;

// ---------------- helpers ----------------
bool ctrSeen(uint32_t c) {
  for (int i = 0; i < SEEN_MAX; i++) if (seenCtr[i] == c) return true;
  return false;
}
void rememberCtr(uint32_t c) { seenCtr[seenPos] = c; seenPos = (seenPos + 1) % SEEN_MAX; }

void pushEvent(const char* type, const char* hatId, uint32_t ctr, const char* via, int rssi,
               bool hasPos, double lat, double lon, float g) {
  Ev& e = evs[nextEvId % EV_MAX];
  e.id = nextEvId++;
  e.ms = millis();
  strlcpy(e.type, type, sizeof(e.type));
  strlcpy(e.hat, hatId, sizeof(e.hat));
  e.ctr = ctr;
  strlcpy(e.via, via, sizeof(e.via));
  e.rssi = rssi;
  e.hasPos = hasPos; e.lat = lat; e.lon = lon; e.g = g;
}

void sendLora(const String& s) {
  if (!loraOk) return;
  LoRa.beginPacket();
  LoRa.print(s);
  LoRa.endPacket();               // blocks ~50-100 ms at SF7
}

void sendUdpToHat(const String& s) {
  udp.beginPacket(hat.ip, HAT_PORT);
  udp.print(s);
  udp.endPacket();
}

// Reply or command to the hat, through whichever link is alive.
void sendToHat(const String& s, const char* via) {
  if (strcmp(via, "wifi") == 0) sendUdpToHat(s);
  else sendLora(s);
}

// Command from the website: use Wi-Fi if the hat was heard there recently, otherwise LoRa.
bool commandHat(const String& s) {
  if (!hat.seen) return false;
  bool wifiFresh = hat.ip != IPAddress(0, 0, 0, 0) && (millis() - hat.lastWifiMs) < WIFI_FRESH_MS;
  if (wifiFresh) sendUdpToHat(s);
  else if (loraOk) sendLora(s);
  else return false;
  return true;
}

// ---------------- message handling (Wi-Fi and LoRa share this) ----------------
void handleMessage(char* msg, const char* via, IPAddress ip, int rssi, float snr) {
  Serial.printf("[%s] %s\n", via, msg);
  char* save = nullptr;
  char* f0 = strtok_r(msg, "|", &save);   // hat id
  char* f1 = strtok_r(nullptr, "|", &save); // type
  char* f2 = strtok_r(nullptr, "|", &save); // counter
  char* f3 = strtok_r(nullptr, "|", &save); // battery (HB) | latitude | PTT state
  char* f4 = strtok_r(nullptr, "|", &save); // longitude
  char* f5 = strtok_r(nullptr, "|", &save); // peak g (FALL)
  if (!f0 || !f1 || !f2 || strlen(f0) > 19) return;
  if (strcmp(f0, "SUP") == 0 || strcmp(f0, "SUPERVISOR") == 0) return;   // our own / old test traffic

  bool isHb = strcmp(f1, "HB") == 0;
  bool isAlert = strcmp(f1, "SOS") == 0 || strcmp(f1, "FALL") == 0 || strcmp(f1, "CANCEL") == 0;
  bool isPos = strcmp(f1, "POS") == 0;
  bool isPtt = strcmp(f1, "PTT") == 0;
  if (!isHb && !isAlert && !isPos && !isPtt) return;
  uint32_t ctr = strtoul(f2, nullptr, 10);

  hat.seen = true;
  strlcpy(hat.id, f0, sizeof(hat.id));
  hat.lastMs = millis();
  strlcpy(hat.via, via, sizeof(hat.via));
  if (strcmp(via, "wifi") == 0) {
    hat.ip = ip;
    hat.lastWifiMs = millis() ? millis() : 1;
  } else {
    hat.rssi = rssi;
    hat.snr = snr;
    hat.lastLoraMs = millis() ? millis() : 1;
  }
  if (isHb && f3) hat.batt = atoi(f3);

  // position: POS, or the "|lat|lon" tail of SOS / FALL ("-" means no fix)
  bool hasPos = false;
  double lat = 0, lon = 0;
  if ((isPos || isAlert) && f3 && f4 && f3[0] != '-' && f4[0] != '-') {
    lat = atof(f3); lon = atof(f4);
    hasPos = (lat != 0 || lon != 0);
    if (hasPos) { hat.hasFix = true; hat.lat = lat; hat.lon = lon; hat.fixMs = millis() ? millis() : 1; }
  }
  if (isPtt && f3) hat.ptt = atoi(f3) == 1;

  // Confirm receipt so the hat can stop retrying. Skip LoRa heartbeats: nobody waits for those
  // and answering them would just fill the LoRa channel.
  if (!((isHb || isPos) && strcmp(via, "lora") == 0) && !isPtt) sendToHat("SUP|ACK|" + String(ctr), via);

  if (isAlert && !ctrSeen(ctr)) {          // a retry or the LoRa twin of a Wi-Fi alert has the same counter
    rememberCtr(ctr);
    float g = (f5 && strcmp(f1, "FALL") == 0) ? atof(f5) : 0;
    pushEvent(f1, f0, ctr, via, rssi, hasPos, lat, lon, g);
    Serial.printf("EVENT #%lu %s from %s via %s\n", (unsigned long)(nextEvId - 1), f1, f0, via);
  }
}

void pollUdp() {
  int n = udp.parsePacket();
  if (n <= 0) return;
  char buf[96];
  int len = udp.read(buf, sizeof(buf) - 1);
  if (len <= 0) return;
  buf[len] = 0;
  handleMessage(buf, "wifi", udp.remoteIP(), 0, 0);
}

void pollLora() {
  if (!loraOk) return;
  int n = LoRa.parsePacket();
  if (n <= 0) return;
  char buf[96];
  int i = 0;
  while (LoRa.available() && i < (int)sizeof(buf) - 1) buf[i++] = (char)LoRa.read();
  buf[i] = 0;
  handleMessage(buf, "lora", IPAddress(0, 0, 0, 0), LoRa.packetRssi(), LoRa.packetSnr());
}

// ---------------- HTTP ----------------
void apiEvents() {
  uint32_t after = server.hasArg("after") ? strtoul(server.arg("after").c_str(), nullptr, 10) : 0;
  uint32_t now = millis();
  String j;
  j.reserve(2500);
  j += "{\"boot\":" + String(bootId);
  j += ",\"up_ms\":" + String(now);
  j += ",\"stations\":" + String(WiFi.softAPgetStationNum());
  j += ",\"lora\":" + String(loraOk ? "true" : "false");
  j += ",\"hat\":";
  if (!hat.seen) {
    j += "null";
  } else {
    j += "{\"id\":\"" + String(hat.id) + "\"";
    j += ",\"age_ms\":" + String(now - hat.lastMs);
    j += ",\"wifi_age_ms\":" + (hat.lastWifiMs ? String(now - hat.lastWifiMs) : String(-1));   // -1 = never heard
    j += ",\"lora_age_ms\":" + (hat.lastLoraMs ? String(now - hat.lastLoraMs) : String(-1));
    j += ",\"batt\":" + String(hat.batt);
    j += ",\"via\":\"" + String(hat.via) + "\"";
    j += ",\"rssi\":" + String(hat.rssi);
    j += ",\"ip\":\"" + (hat.ip == IPAddress(0, 0, 0, 0) ? String("") : hat.ip.toString()) + "\"";
    if (hat.hasFix) j += ",\"lat\":" + String(hat.lat, 6) + ",\"lon\":" + String(hat.lon, 6) + ",\"fix_age_ms\":" + String(now - hat.fixMs);
    j += String(",\"ptt\":") + (hat.ptt ? "true" : "false") + "}";
  }
  j += ",\"events\":[";
  bool first = true;
  uint32_t lo = nextEvId > EV_MAX ? nextEvId - EV_MAX : 1;     // oldest id still in the ring
  for (uint32_t id = max(lo, after + 1); id < nextEvId; id++) {
    Ev& e = evs[id % EV_MAX];
    if (!first) j += ",";
    first = false;
    j += "{\"id\":" + String(e.id) + ",\"age_ms\":" + String(now - e.ms);
    j += ",\"type\":\"" + String(e.type) + "\",\"hat\":\"" + String(e.hat) + "\"";
    j += ",\"ctr\":" + String(e.ctr) + ",\"via\":\"" + String(e.via) + "\",\"rssi\":" + String(e.rssi);
    if (e.hasPos) j += ",\"lat\":" + String(e.lat, 6) + ",\"lon\":" + String(e.lon, 6);
    if (e.g > 0) j += ",\"g\":" + String(e.g, 1);
    j += "}";
  }
  j += "]}";
  server.send(200, "application/json", j);
}

void apiCmd() {
  String c = server.arg("c");
  c.toUpperCase();
  if (c != "BUZZ" && c != "ACKED" && c != "PING" && c != "CAL") {
    server.send(400, "application/json", "{\"ok\":false,\"error\":\"unknown command\"}");
    return;
  }
  bool ok = commandHat("SUP|" + c);
  server.send(200, "application/json", String("{\"ok\":") + (ok ? "true" : "false") + "}");
}

void statusPage() {
  uint32_t now = millis();
  String h = "<!doctype html><meta charset=utf-8><meta name=viewport content='width=device-width'>"
             "<meta http-equiv=refresh content=3><title>PanicHat C3</title>"
             "<body style='font-family:system-ui;max-width:30em;margin:1em auto;padding:0 1em'>"
             "<h2>PanicHat C3 gateway</h2><p>Wi-Fi clients: " + String(WiFi.softAPgetStationNum()) +
             " &middot; LoRa: " + (loraOk ? "ok" : "NOT FOUND") + "</p>";
  if (hat.seen) {
    h += "<p><b>" + String(hat.id) + "</b>, battery " + (hat.batt >= 0 ? String(hat.batt) + "%" : String("n/a")) + "</p>";
    h += "<p>Wi-Fi: " + (hat.lastWifiMs ? String((now - hat.lastWifiMs) / 1000) + " s ago, IP " + hat.ip.toString() : String("never heard")) +
         "<br>LoRa: " + (hat.lastLoraMs ? String((now - hat.lastLoraMs) / 1000) + " s ago, " + String(hat.rssi) + " dBm" : String("never heard")) + "</p>";
  } else {
    h += "<p>No hat heard yet.</p>";
  }
  h += "<p>GPS: " + (hat.hasFix ? String(hat.lat, 6) + ", " + String(hat.lon, 6) + " (" + String((now - hat.fixMs) / 1000) + " s ago)" : String("no position yet")) +
       " &middot; PTT: " + (hat.ptt ? "talking" : "idle") + "</p>";
  h += "<p>Alert events: " + String(nextEvId - 1) + "</p>";
  uint32_t lo = nextEvId > 6 ? nextEvId - 5 : 1;
  for (uint32_t id = nextEvId - 1; id >= lo && id >= 1; id--) {
    Ev& e = evs[id % EV_MAX];
    h += "<div>#" + String(e.id) + " " + e.type + " " + e.hat + " via " + e.via + ", " +
         String((now - e.ms) / 1000) + " s ago</div>";
    if (id == 1) break;
  }
  h += "<p><a href=/api/events>/api/events</a></p>";
  server.send(200, "text/html", h);
}

// ---------------- setup / loop ----------------
void setupLora() {
  SPI.begin(LORA_SCK, LORA_MISO, LORA_MOSI, LORA_NSS);
  LoRa.setPins(LORA_NSS, LORA_RST, LORA_DIO0);
  loraOk = LoRa.begin(LORA_FREQ);
  if (!loraOk) { Serial.println("LoRa init FAILED - check wiring/antenna (SPI version register should be 0x12)"); return; }
  LoRa.setSpreadingFactor(7);
  LoRa.setSignalBandwidth(125E3);
  LoRa.setCodingRate4(5);
  LoRa.enableCrc();
  LoRa.setTxPower(17);            // check module limits, antenna and local rules before real use
  Serial.println("LoRa ready (433 MHz, SF7, BW125, CR4/5)");
}

void setup() {
  Serial.begin(115200);
  delay(500);
  bootId = esp_random();
  Serial.println("\nPanicHat C3 gateway starting");

  setupLora();

  WiFi.mode(WIFI_AP);
  WiFi.softAPConfig(IPAddress(192, 168, 4, 1), IPAddress(192, 168, 4, 1), IPAddress(255, 255, 255, 0));
  bool ap = WiFi.softAP(AP_SSID, AP_PASS, AP_CHANNEL, false, 4);
  // Many C3 SuperMini boards cannot keep clients connected at full TX power. Lower it if joins fail.
  WiFi.setTxPower(WIFI_POWER_8_5dBm);
  Serial.printf("Wi-Fi AP \"%s\" %s, IP %s\n", AP_SSID, ap ? "started" : "FAILED", WiFi.softAPIP().toString().c_str());

  udp.begin(UDP_PORT);
  server.on("/", statusPage);
  server.on("/api/events", apiEvents);
  server.on("/api/cmd", apiCmd);
  server.begin();
  Serial.println("HTTP API ready on http://192.168.4.1");
}

void loop() {
  server.handleClient();
  pollUdp();
  pollLora();
}
