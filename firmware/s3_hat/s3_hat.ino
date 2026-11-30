/*
  PanicHat - S3 hardhat link  (joins the C3's Wi-Fi, SOS + heartbeat, commands, speaker)

  What this does
    - Joins the Wi-Fi network hosted by the C3 ("PanicHat").
    - Sends a heartbeat to the C3 every 5 s over Wi-Fi (UDP).
    - SOS button (GPIO38 to GND): sends SOS over Wi-Fi and, as backup, over LoRa.
      It repeats once a second until the C3 answers with an ACK (max 15 tries).
    - Listens for commands from the C3: BUZZ, ACKED, PING (vibration motor feedback).
    - Plays the supervisor's voice on the MAX98357A (WebSocket ws://<S3-IP>:81/audio,
      16 kHz mono signed 16-bit PCM) - same as the old supervisor_voice_receiver sketch.

  NOT in this sketch: MPU6050 fall detection, GPS, microphone, PTT. Add them one at a time later.
  Battery is not measured yet, so it reports -1 (the website shows "n/a").

  Board:      ESP32-S3 N16R8 (Arduino-ESP32 core 3.x)
  Libraries:  "LoRa" by Sandeep Mistry, "WebSockets" by Markus Sattler

  Pins (LoRa = confirmed working mapping from the handoff; the rest = proposed layout)
    RA-01:  SCK 12, MISO 13, MOSI 11, NSS 10, RESET 9, DIO0 8
    MAX98357A: BCLK 4, LRC 5, DIN 6
    SOS button: GPIO38 -> GND      Vibration driver input: GPIO15 (use a transistor/driver, not a bare motor)

  Messages are listed at the top of c3_gateway.ino.
  Status: written for the PoC, not yet tested on hardware.
*/
#include <WiFi.h>
#include <WiFiUdp.h>
#include <WebSocketsServer.h>
#include <SPI.h>
#include <LoRa.h>
#include "driver/i2s_std.h"

// ---------------- settings ----------------
static const char* HAT_ID    = "HAT-01";
static const char* WIFI_SSID = "PanicHat";      // must match AP_SSID in the C3 sketch
static const char* WIFI_PASS = "panichat1";     // must match AP_PASS
static const IPAddress C3_IP(192, 168, 4, 1);
static const uint16_t  C3_PORT  = 4210;         // C3 listens here
static const uint16_t  HAT_PORT = 4211;         // we listen here

#define PIN_SOS   38
#define PIN_VIB   15
#define LORA_SCK  12
#define LORA_MISO 13
#define LORA_MOSI 11
#define LORA_NSS  10
#define LORA_RST   9
#define LORA_DIO0  8
#define I2S_BCLK   4
#define I2S_WS     5
#define I2S_DOUT   6
static const uint32_t SAMPLE_RATE = 16000;

static const uint32_t HB_EVERY_MS      = 5000;
static const uint32_t HB_LORA_EVERY_MS = 30000;  // only used while Wi-Fi is down
static const uint32_t RETRY_EVERY_MS   = 1000;
static const uint8_t  MAX_TRIES        = 15;

// ---------------- state ----------------
WiFiUDP udp;
WebSocketsServer ws(81);
i2s_chan_handle_t txHandle = nullptr;
bool loraOk = false, wsStarted = false;
uint32_t ctr = 0;
uint32_t lastHb = 0, lastLoraHb = 0, lastAckMs = 0;

struct Pending { bool active; char type[8]; uint32_t ctr; uint32_t lastSend; uint8_t tries; } pend = {false, "", 0, 0, 0};

// ---------------- vibration (non-blocking) ----------------
uint8_t vibLeft = 0; bool vibOn = false; uint32_t vibT = 0; uint16_t vibOnMs = 0, vibOffMs = 0;
void vibrate(uint8_t n, uint16_t onMs, uint16_t offMs) {
  vibLeft = n; vibOnMs = onMs; vibOffMs = offMs; vibOn = false; vibT = millis() - offMs;
}
void vibTick() {
  if (!vibLeft && !vibOn) return;
  uint32_t now = millis();
  if (vibOn) {
    if (now - vibT >= vibOnMs) { digitalWrite(PIN_VIB, LOW); vibOn = false; vibT = now; if (vibLeft) vibLeft--; }
  } else if (vibLeft && now - vibT >= vibOffMs) {
    digitalWrite(PIN_VIB, HIGH); vibOn = true; vibT = now;
  }
}

// ---------------- sending ----------------
int batteryPct() { return -1; }   // not measured yet

void sendUdp(const String& s) {
  if (WiFi.status() != WL_CONNECTED) return;
  udp.beginPacket(C3_IP, C3_PORT);
  udp.print(s);
  udp.endPacket();
}
void sendLora(const String& s) {
  if (!loraOk) return;
  LoRa.beginPacket();
  LoRa.print(s);
  LoRa.endPacket();
}

String frame(const char* type, uint32_t c, int extra = -2) {
  String s = String(HAT_ID) + "|" + type + "|" + String(c);
  if (extra != -2) s += "|" + String(extra);
  return s;
}

void sendHeartbeat(bool viaLora) {
  String s = frame("HB", ++ctr, batteryPct());
  if (viaLora) sendLora(s); else sendUdp(s);
}

void startAlert(const char* type) {
  pend.active = true;
  strlcpy(pend.type, type, sizeof(pend.type));
  pend.ctr = ++ctr;
  pend.tries = 0;
  pend.lastSend = 0;          // send on the next tick
  Serial.printf("ALERT %s ctr=%lu\n", type, (unsigned long)pend.ctr);
}

void alertTick() {
  if (!pend.active) return;
  uint32_t now = millis();
  if (pend.lastSend != 0 && now - pend.lastSend < RETRY_EVERY_MS) return;
  if (pend.tries >= MAX_TRIES) {
    pend.active = false;
    Serial.println("No ACK from C3 after 15 tries - giving up");
    vibrate(5, 80, 80);         // 5 quick pulses = "not confirmed"
    return;
  }
  String s = frame(pend.type, pend.ctr);
  sendUdp(s);
  if (pend.tries % 2 == 0) sendLora(s);   // LoRa on every other try so it is not flooded
  pend.tries++;
  pend.lastSend = now ? now : 1;
}

// ---------------- receiving ----------------
void handleCommand(char* msg, const char* via) {
  Serial.printf("[%s] %s\n", via, msg);
  char* save = nullptr;
  char* a = strtok_r(msg, "|", &save);
  char* b = strtok_r(nullptr, "|", &save);
  char* c = strtok_r(nullptr, "|", &save);
  if (!a || !b || strcmp(a, "SUP") != 0) return;
  lastAckMs = millis();
  if (strcmp(b, "ACK") == 0 && c) {
    if (pend.active && strtoul(c, nullptr, 10) == pend.ctr) {
      pend.active = false;
      Serial.println("C3 confirmed the alert");
      vibrate(1, 200, 0);           // one pulse = "alert was received"
    }
  } else if (strcmp(b, "BUZZ") == 0) {
    vibrate(3, 250, 150);
  } else if (strcmp(b, "ACKED") == 0) {
    vibrate(2, 600, 200);           // two long pulses = "a supervisor acknowledged you"
  } else if (strcmp(b, "PING") == 0) {
    sendHeartbeat(false);
  }
}

void pollUdp() {
  int n = udp.parsePacket();
  if (n <= 0) return;
  char buf[64];
  int len = udp.read(buf, sizeof(buf) - 1);
  if (len <= 0) return;
  buf[len] = 0;
  handleCommand(buf, "wifi");
}

void pollLora() {
  if (!loraOk) return;
  int n = LoRa.parsePacket();
  if (n <= 0) return;
  char buf[64];
  int i = 0;
  while (LoRa.available() && i < (int)sizeof(buf) - 1) buf[i++] = (char)LoRa.read();
  buf[i] = 0;
  handleCommand(buf, "lora");
}

// ---------------- audio ----------------
void setupI2S() {
  i2s_chan_config_t chanCfg = I2S_CHANNEL_DEFAULT_CONFIG(I2S_NUM_0, I2S_ROLE_MASTER);
  ESP_ERROR_CHECK(i2s_new_channel(&chanCfg, &txHandle, nullptr));
  i2s_std_config_t stdCfg = {
    .clk_cfg = I2S_STD_CLK_DEFAULT_CONFIG(SAMPLE_RATE),
    .slot_cfg = I2S_STD_PHILIPS_SLOT_DEFAULT_CONFIG(I2S_DATA_BIT_WIDTH_16BIT, I2S_SLOT_MODE_STEREO),
    .gpio_cfg = {
      .mclk = I2S_GPIO_UNUSED,
      .bclk = (gpio_num_t)I2S_BCLK,
      .ws = (gpio_num_t)I2S_WS,
      .dout = (gpio_num_t)I2S_DOUT,
      .din = I2S_GPIO_UNUSED,
      .invert_flags = { .mclk_inv = false, .bclk_inv = false, .ws_inv = false },
    },
  };
  ESP_ERROR_CHECK(i2s_channel_init_std_mode(txHandle, &stdCfg));
  ESP_ERROR_CHECK(i2s_channel_enable(txHandle));
}

void onWsEvent(uint8_t num, WStype_t type, uint8_t* payload, size_t length) {
  if (type == WStype_CONNECTED) Serial.printf("Voice: supervisor connected (client %u)\n", num);
  else if (type == WStype_DISCONNECTED) Serial.printf("Voice: supervisor disconnected (client %u)\n", num);
  else if (type == WStype_BIN) {
    if (!txHandle || length < 2) return;
    const int16_t* mono = reinterpret_cast<const int16_t*>(payload);
    size_t samples = length / sizeof(int16_t);
    static int16_t stereo[4096];             // up to 2048 mono samples per frame
    if (samples > 2048) samples = 2048;
    for (size_t i = 0; i < samples; i++) { stereo[i * 2] = mono[i]; stereo[i * 2 + 1] = mono[i]; }
    size_t written = 0;
    i2s_channel_write(txHandle, stereo, samples * 2 * sizeof(int16_t), &written, portMAX_DELAY);
  }
}

// ---------------- setup / loop ----------------
void setupLora() {
  SPI.begin(LORA_SCK, LORA_MISO, LORA_MOSI, LORA_NSS);
  LoRa.setPins(LORA_NSS, LORA_RST, LORA_DIO0);
  loraOk = LoRa.begin(433E6);
  if (!loraOk) { Serial.println("LoRa init FAILED (Wi-Fi still works)"); return; }
  LoRa.setSpreadingFactor(7);
  LoRa.setSignalBandwidth(125E3);
  LoRa.setCodingRate4(5);
  LoRa.enableCrc();
  LoRa.setTxPower(17);
  Serial.println("LoRa ready");
}

void setup() {
  Serial.begin(115200);
  delay(500);
  pinMode(PIN_SOS, INPUT_PULLUP);
  pinMode(PIN_VIB, OUTPUT);
  digitalWrite(PIN_VIB, LOW);
  ctr = esp_random() & 0x3FFFFFFF;     // random start so a reboot never reuses recent counters

  setupLora();
  setupI2S();

  WiFi.mode(WIFI_STA);
  WiFi.setAutoReconnect(true);
  WiFi.begin(WIFI_SSID, WIFI_PASS);
  Serial.print("Joining Wi-Fi \"PanicHat\"");
  uint32_t t0 = millis();
  while (WiFi.status() != WL_CONNECTED && millis() - t0 < 15000) { delay(300); Serial.print("."); }
  Serial.println();
  if (WiFi.status() == WL_CONNECTED) Serial.printf("Connected. S3 IP: %s\n", WiFi.localIP().toString().c_str());
  else Serial.println("Not connected yet - will keep trying. LoRa still works.");

  udp.begin(HAT_PORT);
  Serial.println("Hat ready. Press the SOS button to test.");
}

void loop() {
  uint32_t now = millis();

  if (!wsStarted && WiFi.status() == WL_CONNECTED) {
    ws.begin(); ws.onEvent(onWsEvent); wsStarted = true;
    Serial.println("Voice receiver ready: ws://" + WiFi.localIP().toString() + ":81/audio");
  }
  if (wsStarted) ws.loop();

  // SOS button with simple debounce (active low)
  static bool lastRaw = HIGH, stable = HIGH; static uint32_t changed = 0;
  bool raw = digitalRead(PIN_SOS);
  if (raw != lastRaw) { lastRaw = raw; changed = now; }
  if (now - changed > 40 && raw != stable) {
    stable = raw;
    if (stable == LOW) startAlert("SOS");
  }

  alertTick();

  if (now - lastHb >= HB_EVERY_MS) {
    lastHb = now;
    if (WiFi.status() == WL_CONNECTED) sendHeartbeat(false);
  }
  if (WiFi.status() != WL_CONNECTED && now - lastLoraHb >= HB_LORA_EVERY_MS) {
    lastLoraHb = now;
    sendHeartbeat(true);
  }

  pollUdp();
  pollLora();
  vibTick();
}
