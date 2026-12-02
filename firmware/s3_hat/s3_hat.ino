/*
  PanicHat - S3 hardhat firmware

  Links      Wi-Fi to the C3 ("PanicHat", UDP) is the main link; LoRa is the always-on backup.
  SOS        Press the SOS button: sent immediately on both links, repeated every second until the C3 confirms.
  Fall       MPU6050: free-fall -> impact -> lying still. A confirmed fall sends FALL immediately (with the peak g).
             For 30 s afterwards a press of the PTT button sends CANCEL ("I'm OK") instead of talking.
  GPS        NEO-6M. Position goes to the C3 every 10 s (Wi-Fi) / 60 s (LoRa). SOS and FALL carry the last position.
  PTT        Hold the button to talk: the microphone is streamed to ws://<S3-IP>:82 (the Voice page listens).
             While you hold it the speaker is muted so it does not feed back.
  Voice in   ws://<S3-IP>:81/audio receives 16 kHz mono 16-bit PCM from the Voice page and plays it.
  Vibration  1 short = sent / PTT on | 1 long = C3 confirmed | 2 long = supervisor acknowledged | 3 = buzz from site
             4 quick = fall detected | 5 fast = alert NOT confirmed | calibration: 1 long start, 2 short ok, 5 fast failed

  Calibration  Keeps the gyro bias and accelerometer scale in flash. Lay the hat still on a table, then either
               send C on the serial monitor, or hold PTT while powering on. It also runs by itself on first boot.

  Serial (115200)   C calibrate | D live g / gyro stream on-off | S test SOS | F test FALL | G GPS | R status

  Board:      ESP32-S3 N16R8, Arduino-ESP32 core 3.x
  Libraries:  LoRa (Sandeep Mistry), WebSockets (Markus Sattler), TinyGPSPlus (Mikal Hart)

  Pins   LoRa (confirmed): SCK 12, MISO 13, MOSI 11, NSS 10, RESET 9, DIO0 8
         MPU6050: SDA 1, SCL 2          GPS: NEO-6M TX -> GPIO18, NEO-6M RX <- GPIO17
         MAX98357A: BCLK 4, LRC 5, DIN 6          INMP441: SCK 7, WS 16, SD 21 (L/R to GND)
         SOS button GPIO38 -> GND       PTT button GPIO47 -> GND (confirm it is exposed on your board)
         Vibration driver input GPIO15 (transistor + diode, never a bare motor)

  Status: written for the PoC. The fall thresholds below are starting values, NOT validated:
  record real data with the D command and tune them before trusting this to detect falls.
*/
#include <WiFi.h>
#include <WiFiUdp.h>
#include <WebSocketsServer.h>
#include <SPI.h>
#include <LoRa.h>
#include <Wire.h>
#include <Preferences.h>
#include <TinyGPSPlus.h>
#include "driver/i2s_std.h"
#include "esp_idf_version.h"

// ---------------- settings ----------------
static const char* HAT_ID    = "HAT-01";
static const char* WIFI_SSID = "PanicHat";      // must match AP_SSID in the C3 sketch
static const char* WIFI_PASS = "panichat1";     // must match AP_PASS
static const IPAddress C3_IP(192, 168, 4, 1);
static const uint16_t  C3_PORT  = 4210;         // C3 listens here
static const uint16_t  HAT_PORT = 4211;         // we listen here

#define PIN_SOS    38
#define PIN_PTT    47
#define PIN_VIB    15
#define LORA_SCK   12
#define LORA_MISO  13
#define LORA_MOSI  11
#define LORA_NSS   10
#define LORA_RST    9
#define LORA_DIO0   8
#define I2C_SDA     1
#define I2C_SCL     2
#define GPS_RX_PIN 18      // ESP32 RX  <- NEO-6M TX
#define GPS_TX_PIN 17      // ESP32 TX  -> NEO-6M RX
#define SPK_BCLK    4
#define SPK_WS      5
#define SPK_DOUT    6
#define MIC_SCK     7
#define MIC_WS     16
#define MIC_SD     21
static const uint32_t SAMPLE_RATE = 16000;
static const int      MIC_SHIFT   = 14;         // 32-bit INMP441 sample >> this = 16-bit. Lower = louder.

static const uint32_t HB_EVERY_MS       = 5000;    // Wi-Fi heartbeat
static const uint32_t HB_LORA_EVERY_MS  = 30000;   // LoRa heartbeat (backup link stays monitored)
static const uint32_t POS_EVERY_MS      = 10000;   // GPS position over Wi-Fi
static const uint32_t POS_LORA_EVERY_MS = 60000;   // GPS position over LoRa
static const uint32_t FIX_MAX_AGE_MS    = 300000;  // alerts may carry a position up to this old
static const uint32_t RETRY_EVERY_MS    = 1000;
static const uint8_t  MAX_TRIES         = 15;

// ---- fall detection (starting values, tune with real data) ----
static const float    FREEFALL_G          = 0.5f;   // total acceleration below this = falling
static const uint32_t FREEFALL_MIN_MS     = 60;
static const uint32_t FREEFALL_TO_IMPACT_MS = 1000; // impact must follow within this
static const float    IMPACT_G            = 3.0f;   // impact after free-fall
static const float    HARD_IMPACT_G       = 8.0f;   // a very hard hit counts even without a clean free-fall
static const uint32_t SETTLE_MS           = 400;    // let the bounce die down before checking stillness
static const float    STILL_ACC_BAND      = 0.25f;  // |g - 1| below this = not moving
static const float    STILL_GYRO_DPS      = 40.0f;  // rotation below this = not moving
static const uint32_t STILL_MS            = 2000;   // must stay still this long after the impact
static const uint32_t STILL_GIVEUP_MS     = 8000;   // moving again = he got up, no alert
static const uint32_t FALL_COOLDOWN_MS    = 30000;
static const uint32_t FALL_CANCEL_MS      = 30000;  // PTT cancels within this long (matches the site's cancel window)

// ---------------- state ----------------
WiFiUDP udp;
WebSocketsServer wsIn(81);     // voice from the site -> speaker
WebSocketsServer wsMic(82);    // microphone -> the site (while PTT is held)
HardwareSerial gpsSerial(1);
TinyGPSPlus gps;
Preferences prefs;
i2s_chan_handle_t spkHandle = nullptr, micHandle = nullptr;

bool loraOk = false, wsStarted = false, pttActive = false, micEnabled = false, debugStream = false;
uint32_t ctr = 0;
uint32_t lastHb = 0, lastLoraHb = 0, lastPos = 0, lastLoraPos = 0, lastGpsLog = 0, fallCancelUntil = 0;
double fixLat = 0, fixLon = 0;
uint32_t fixAt = 0;            // millis() of the last valid fix, 0 = never

struct Pending { bool active; char type[8]; String frame; uint32_t ctr; uint32_t lastSend; uint8_t tries; };
Pending pend = {false, "", "", 0, 0, 0};

// Btn must be declared before any function that uses it: the Arduino IDE puts its auto-generated
// prototypes above the first function, so a struct defined further down is unknown there.
struct Btn { uint8_t pin; bool stable; bool lastRaw; uint32_t changed; };
int readBtn(Btn& b, uint32_t now);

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

// =====================================================================================
//  MPU6050: calibration + fall detection (runs in its own task so audio never delays it)
// =====================================================================================
#define MPU_ADDR 0x68
struct Cal { float gyroBias[3]; float accScale; bool valid; } cal = {{0, 0, 0}, 1.0f, false};
volatile bool    calReq = false;
volatile int8_t  calResult = 0;      // 1 = ok, -1 = failed (the main loop vibrates and clears it)
volatile bool    fallFlag = false;
volatile float   fallPeak = 0;
volatile float   liveG = 1.0f, liveGyro = 0.0f;
volatile int     fallState = 0;      // 0 idle, 1 free-fall, 2 impact, 3 checking stillness
bool             imuOk = false;

bool mpuWrite(uint8_t reg, uint8_t v) {
  Wire.beginTransmission(MPU_ADDR); Wire.write(reg); Wire.write(v);
  return Wire.endTransmission() == 0;
}

// raw = true: no calibration applied (used while calibrating)
bool mpuRead(float acc[3], float gyr[3], bool raw = false) {
  Wire.beginTransmission(MPU_ADDR); Wire.write(0x3B);
  if (Wire.endTransmission(false) != 0) return false;
  if (Wire.requestFrom((uint8_t)MPU_ADDR, (uint8_t)14) != 14) return false;
  int16_t r[7];
  for (int i = 0; i < 7; i++) { int16_t hi = Wire.read(); int16_t lo = Wire.read(); r[i] = (hi << 8) | lo; }
  for (int i = 0; i < 3; i++) {
    acc[i] = r[i] / 2048.0f;                              // +-16 g range
    gyr[i] = r[4 + i] / 65.5f;                            // +-500 dps range
    if (!raw) { acc[i] *= cal.accScale; gyr[i] -= cal.gyroBias[i]; }
  }
  return true;
}

bool mpuInit() {
  Wire.begin(I2C_SDA, I2C_SCL);
  Wire.setClock(400000);
  if (!mpuWrite(0x6B, 0x00)) return false;   // wake up
  delay(50);
  mpuWrite(0x6B, 0x01);                      // clock from gyro X
  mpuWrite(0x1A, 0x01);                      // low-pass about 184 Hz
  mpuWrite(0x1B, 0x08);                      // gyro +-500 dps
  mpuWrite(0x1C, 0x18);                      // accel +-16 g
  return true;
}

void loadCal() {
  prefs.begin("panichat", true);
  cal.valid = prefs.getBool("calok", false);
  if (cal.valid) {
    cal.gyroBias[0] = prefs.getFloat("gx", 0); cal.gyroBias[1] = prefs.getFloat("gy", 0);
    cal.gyroBias[2] = prefs.getFloat("gz", 0); cal.accScale = prefs.getFloat("as", 1.0f);
  }
  prefs.end();
}

// Hat must lie still for about 2 s. Returns false (and keeps the old values) if it moved.
bool calibrate() {
  Serial.println("Calibrating: keep the hat completely still for 2 seconds...");
  const int N = 400;
  static float gs[N][3];
  double sg[3] = {0, 0, 0}, sa = 0;
  float aMin = 99, aMax = 0;
  for (int n = 0; n < N; n++) {
    float a[3], g[3];
    if (!mpuRead(a, g, true)) { Serial.println("Calibration failed: MPU6050 not answering"); return false; }
    float am = sqrtf(a[0] * a[0] + a[1] * a[1] + a[2] * a[2]);
    for (int i = 0; i < 3; i++) { gs[n][i] = g[i]; sg[i] += g[i]; }
    sa += am; if (am < aMin) aMin = am; if (am > aMax) aMax = am;
    vTaskDelay(pdMS_TO_TICKS(5));
  }
  float mean[3] = {(float)(sg[0] / N), (float)(sg[1] / N), (float)(sg[2] / N)};
  float meanA = (float)(sa / N), spread = 0;
  for (int n = 0; n < N; n++)
    for (int i = 0; i < 3; i++) { float d = fabsf(gs[n][i] - mean[i]); if (d > spread) spread = d; }
  if (spread > 3.0f || (aMax - aMin) > 0.15f || meanA < 0.85f || meanA > 1.15f) {
    Serial.printf("Calibration failed: hat moved (gyro spread %.1f dps, accel %.2f-%.2f g). Try again.\n", spread, aMin, aMax);
    return false;
  }
  for (int i = 0; i < 3; i++) cal.gyroBias[i] = mean[i];
  cal.accScale = 1.0f / meanA;               // at rest the total must read exactly 1 g
  cal.valid = true;
  prefs.begin("panichat", false);
  prefs.putBool("calok", true);
  prefs.putFloat("gx", mean[0]); prefs.putFloat("gy", mean[1]); prefs.putFloat("gz", mean[2]);
  prefs.putFloat("as", cal.accScale);
  prefs.end();
  Serial.printf("Calibrated: gyro bias %.2f %.2f %.2f dps, accel scale %.4f (rest was %.3f g)\n",
                mean[0], mean[1], mean[2], cal.accScale, meanA);
  return true;
}

// one step of the fall state machine (called every 5 ms from the IMU task)
void fallStep(float a, float gyro, uint32_t now) {
  static uint32_t ffStart = 0, tState = 0, stillStart = 0, lastFall = 0;
  static float peak = 0;
  static bool haveFall = false;
  if (haveFall && now - lastFall < FALL_COOLDOWN_MS) { fallState = 0; ffStart = 0; return; }
  switch (fallState) {
    case 0:
      if (a < FREEFALL_G) {
        if (!ffStart) ffStart = now;
        if (now - ffStart >= FREEFALL_MIN_MS) { fallState = 1; tState = now; }
      } else ffStart = 0;
      if (a >= HARD_IMPACT_G) { fallState = 2; tState = now; peak = a; }
      break;
    case 1:
      if (a >= IMPACT_G) { fallState = 2; tState = now; peak = a; }
      else if (now - tState > FREEFALL_TO_IMPACT_MS) { fallState = 0; ffStart = 0; }
      break;
    case 2:
      if (a > peak) peak = a;
      if (now - tState >= SETTLE_MS) { fallState = 3; tState = now; stillStart = 0; }
      break;
    case 3: {
      bool still = fabsf(a - 1.0f) < STILL_ACC_BAND && gyro < STILL_GYRO_DPS;
      if (still) {
        if (!stillStart) stillStart = now;
        if (now - stillStart >= STILL_MS) {
          fallPeak = peak; fallFlag = true; lastFall = now; haveFall = true; fallState = 0; ffStart = 0;
        }
      } else stillStart = 0;
      if (now - tState > STILL_GIVEUP_MS) { fallState = 0; ffStart = 0; }
      break;
    }
  }
}

void imuTask(void*) {
  for (;;) {
    if (calReq) { calReq = false; calResult = calibrate() ? 1 : -1; }
    float a[3], g[3];
    if (mpuRead(a, g)) {
      float am = sqrtf(a[0] * a[0] + a[1] * a[1] + a[2] * a[2]);
      float gm = sqrtf(g[0] * g[0] + g[1] * g[1] + g[2] * g[2]);
      liveG = am; liveGyro = gm;
      fallStep(am, gm, millis());
    }
    vTaskDelay(pdMS_TO_TICKS(5));
  }
}

// =====================================================================================
//  Sending
// =====================================================================================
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

bool haveFix() { return fixAt != 0 && millis() - fixAt < FIX_MAX_AGE_MS; }
String posFields() {                       // "|lat|lon" or "|-|-" when there is no usable fix
  if (!haveFix()) return "|-|-";
  return "|" + String(fixLat, 6) + "|" + String(fixLon, 6);
}

String frame(const char* type, uint32_t c, const String& tail = "") {
  return String(HAT_ID) + "|" + type + "|" + String(c) + tail;
}

void sendHeartbeat(bool viaLora) {
  String s = frame("HB", ++ctr, "|" + String(batteryPct()));
  if (viaLora) sendLora(s); else sendUdp(s);
}
void sendPosition(bool viaLora) {
  if (!haveFix()) return;
  String s = frame("POS", ++ctr, posFields());
  if (viaLora) sendLora(s); else sendUdp(s);
}

// SOS / FALL / CANCEL: repeated until the C3 confirms
void startAlert(const char* type, float peakG = 0) {
  pend.active = true;
  strlcpy(pend.type, type, sizeof(pend.type));
  pend.ctr = ++ctr;
  String tail = strcmp(type, "CANCEL") == 0 ? "" : posFields();
  if (peakG > 0) tail += "|" + String(peakG, 1);
  pend.frame = frame(type, pend.ctr, tail);
  pend.tries = 0;
  pend.lastSend = 0;
  Serial.printf("ALERT %s ctr=%lu\n", type, (unsigned long)pend.ctr);
}

void alertTick() {
  if (!pend.active) return;
  uint32_t now = millis();
  if (pend.lastSend != 0 && now - pend.lastSend < RETRY_EVERY_MS) return;
  if (pend.tries >= MAX_TRIES) {
    pend.active = false;
    Serial.println("No ACK from C3 after 15 tries - giving up");
    vibrate(5, 80, 80);
    return;
  }
  sendUdp(pend.frame);
  if (pend.tries % 2 == 0) sendLora(pend.frame);   // LoRa on every other try so it is not flooded
  pend.tries++;
  pend.lastSend = now ? now : 1;
}

// =====================================================================================
//  Receiving (commands from the C3)
// =====================================================================================
void handleCommand(char* msg, const char* via) {
  Serial.printf("[%s] %s\n", via, msg);
  char* save = nullptr;
  char* a = strtok_r(msg, "|", &save);
  char* b = strtok_r(nullptr, "|", &save);
  char* c = strtok_r(nullptr, "|", &save);
  if (!a || !b || strcmp(a, "SUP") != 0) return;
  if (strcmp(b, "CAL") == 0) {
    if (!imuOk) {
      calResult = -1;
      Serial.println("Website calibration request failed: MPU6050 not available");
    } else if (!calReq) {
      calReq = true;
      vibrate(1, 400, 0); // calibration started
      Serial.println("Calibration requested from website");
    }
  } else if (strcmp(b, "ACK") == 0 && c) {
    if (pend.active && strtoul(c, nullptr, 10) == pend.ctr) {
      pend.active = false;
      Serial.println("C3 confirmed the alert");
      vibrate(1, 400, 0);           // one long pulse = "received"
    }
  } else if (strcmp(b, "BUZZ") == 0) {
    vibrate(3, 250, 150);
  } else if (strcmp(b, "ACKED") == 0) {
    vibrate(2, 600, 200);           // two long = a supervisor acknowledged you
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

// =====================================================================================
//  Audio: speaker (voice from the site) and microphone (PTT)
// =====================================================================================
void setupSpeaker() {
  i2s_chan_config_t chanCfg = I2S_CHANNEL_DEFAULT_CONFIG(I2S_NUM_0, I2S_ROLE_MASTER);
  chanCfg.dma_desc_num = 8;
  chanCfg.dma_frame_num = 480;       // 8 x 480 frames = 240 ms of cushion against Wi-Fi jitter
  // When the data runs out, play silence instead of replaying the last buffer (that sounds like static).
#if ESP_IDF_VERSION >= ESP_IDF_VERSION_VAL(5, 4, 0)
  chanCfg.auto_clear_after_cb = true;
#else
  chanCfg.auto_clear = true;
#endif
  ESP_ERROR_CHECK(i2s_new_channel(&chanCfg, &spkHandle, nullptr));
  i2s_std_config_t cfg = {
    .clk_cfg = I2S_STD_CLK_DEFAULT_CONFIG(SAMPLE_RATE),
    .slot_cfg = I2S_STD_PHILIPS_SLOT_DEFAULT_CONFIG(I2S_DATA_BIT_WIDTH_16BIT, I2S_SLOT_MODE_STEREO),
    .gpio_cfg = {
      .mclk = I2S_GPIO_UNUSED, .bclk = (gpio_num_t)SPK_BCLK, .ws = (gpio_num_t)SPK_WS,
      .dout = (gpio_num_t)SPK_DOUT, .din = I2S_GPIO_UNUSED,
      .invert_flags = { .mclk_inv = false, .bclk_inv = false, .ws_inv = false },
    },
  };
  ESP_ERROR_CHECK(i2s_channel_init_std_mode(spkHandle, &cfg));
  ESP_ERROR_CHECK(i2s_channel_enable(spkHandle));
}

void setupMic() {
  i2s_chan_config_t chanCfg = I2S_CHANNEL_DEFAULT_CONFIG(I2S_NUM_1, I2S_ROLE_MASTER);
  ESP_ERROR_CHECK(i2s_new_channel(&chanCfg, nullptr, &micHandle));
  i2s_std_config_t cfg = {
    .clk_cfg = I2S_STD_CLK_DEFAULT_CONFIG(SAMPLE_RATE),
    .slot_cfg = I2S_STD_PHILIPS_SLOT_DEFAULT_CONFIG(I2S_DATA_BIT_WIDTH_32BIT, I2S_SLOT_MODE_MONO),
    .gpio_cfg = {
      .mclk = I2S_GPIO_UNUSED, .bclk = (gpio_num_t)MIC_SCK, .ws = (gpio_num_t)MIC_WS,
      .dout = I2S_GPIO_UNUSED, .din = (gpio_num_t)MIC_SD,
      .invert_flags = { .mclk_inv = false, .bclk_inv = false, .ws_inv = false },
    },
  };
  cfg.slot_cfg.slot_mask = I2S_STD_SLOT_LEFT;      // INMP441 L/R pin to GND = left channel
  ESP_ERROR_CHECK(i2s_channel_init_std_mode(micHandle, &cfg));
}

void micEnable(bool on) {
  if (on == micEnabled || !micHandle) return;
  if (on) i2s_channel_enable(micHandle); else i2s_channel_disable(micHandle);
  micEnabled = on;
}

void micStreamTick() {
  if (!pttActive || !micEnabled) return;
  static int32_t raw[256];
  static int16_t pcm[256];
  size_t got = 0;
  // A read that times out still returns the samples it did get: keep them (throwing them away chops the audio).
  i2s_channel_read(micHandle, raw, sizeof(raw), &got, 30);
  if (got < sizeof(int32_t)) return;
  size_t n = got / sizeof(int32_t);
  for (size_t i = 0; i < n; i++) {
    int32_t v = raw[i] >> MIC_SHIFT;
    pcm[i] = (int16_t)(v > 32767 ? 32767 : (v < -32768 ? -32768 : v));
  }
  wsMic.broadcastBIN((uint8_t*)pcm, n * sizeof(int16_t));
}

void onWsIn(uint8_t num, WStype_t type, uint8_t* payload, size_t length) {
  if (type == WStype_CONNECTED) Serial.printf("Voice in: supervisor connected (client %u)\n", num);
  else if (type == WStype_DISCONNECTED) Serial.printf("Voice in: supervisor disconnected (client %u)\n", num);
  else if (type == WStype_BIN) {
    if (!spkHandle || length < 2 || pttActive) return;     // muted while the worker is talking
    size_t samples = length / sizeof(int16_t);
    static int16_t stereo[4096];
    if (samples > 2048) samples = 2048;
    for (size_t i = 0; i < samples; i++) {
      int16_t v;
      memcpy(&v, payload + i * sizeof(int16_t), sizeof(v));     // payload may not be 2-byte aligned
      stereo[i * 2] = v; stereo[i * 2 + 1] = v;
    }
    size_t written = 0;
    i2s_channel_write(spkHandle, stereo, samples * 2 * sizeof(int16_t), &written, portMAX_DELAY);
  }
}

void onWsMic(uint8_t num, WStype_t type, uint8_t*, size_t) {
  if (type == WStype_CONNECTED) Serial.printf("Mic: site is listening (client %u)\n", num);
  else if (type == WStype_DISCONNECTED) Serial.printf("Mic: site stopped listening (client %u)\n", num);
}

// ---- hardware self-tests (Serial: T = speaker tone, M = microphone level) ----
void speakerTest() {
  if (!spkHandle) { Serial.println("Speaker not initialised"); return; }
  Serial.println("Speaker test: 1 s tone at 440 Hz. A clean tone = amp and wiring are fine. Static = check BCLK/LRC/DIN wiring and amp power.");
  static int16_t buf[512];                       // 256 stereo frames
  float phase = 0;
  const float step = 2.0f * 3.14159265f * 440.0f / (float)SAMPLE_RATE;
  for (int blk = 0; blk < 63; blk++) {           // 63 x 256 frames = about 1 s at 16 kHz
    for (int i = 0; i < 256; i++) {
      int16_t v = (int16_t)(sinf(phase) * 6000);
      phase += step; if (phase > 6.2831853f) phase -= 6.2831853f;
      buf[i * 2] = v; buf[i * 2 + 1] = v;
    }
    size_t w = 0;
    i2s_channel_write(spkHandle, buf, sizeof(buf), &w, 1000);
  }
  Serial.println("Speaker test done.");
}

void micTest() {
  if (!micHandle) { Serial.println("Mic not initialised"); return; }
  if (pttActive) { Serial.println("Release PTT first"); return; }
  Serial.println("Mic test (3 s): talk or clap next to the INMP441. Numbers are 16-bit sample levels.");
  micEnable(true);
  static int32_t raw[256];
  uint32_t t0 = millis(), lastPrint = t0;
  int32_t peak = 0; int64_t sum = 0; uint32_t cnt = 0;
  while (millis() - t0 < 3000) {
    size_t got = 0;
    i2s_channel_read(micHandle, raw, sizeof(raw), &got, 30);
    size_t n = got / sizeof(int32_t);
    for (size_t i = 0; i < n; i++) {
      int32_t v = raw[i] >> MIC_SHIFT;
      if (v > 32767) v = 32767;
      if (v < -32768) v = -32768;
      int32_t a = v < 0 ? -v : v;
      if (a > peak) peak = a;
      sum += a; cnt++;
    }
    if (millis() - lastPrint >= 500) {
      Serial.printf("  peak %ld  average %ld  first raw sample 0x%08lX\n", (long)peak, cnt ? (long)(sum / (int64_t)cnt) : 0L, (unsigned long)raw[0]);
      peak = 0; sum = 0; cnt = 0; lastPrint = millis();
    }
  }
  micEnable(false);
  Serial.println("Mic test done. Numbers move when you talk = mic works. Always 0 = no data: check SD->GPIO21, SCK->GPIO7, WS->GPIO16, L/R->GND, VDD->3.3V.");
}

// =====================================================================================
//  Buttons
// =====================================================================================
Btn btnSos = {PIN_SOS, HIGH, HIGH, 0}, btnPtt = {PIN_PTT, HIGH, HIGH, 0};

// returns -1 on press, +1 on release, 0 otherwise (active low, 40 ms debounce)
int readBtn(Btn& b, uint32_t now) {
  bool raw = digitalRead(b.pin);
  if (raw != b.lastRaw) { b.lastRaw = raw; b.changed = now; }
  if (now - b.changed > 40 && raw != b.stable) { b.stable = raw; return raw == LOW ? -1 : 1; }
  return 0;
}

void pttPress() {
  if (millis() < fallCancelUntil) {            // within the cancel window after a fall: "I'm OK"
    fallCancelUntil = 0;
    startAlert("CANCEL");
    vibrate(2, 120, 100);
    return;
  }
  pttActive = true;
  micEnable(true);
  sendUdp(frame("PTT", ++ctr, "|1"));
  vibrate(1, 40, 0);
}
void pttRelease() {
  if (!pttActive) return;
  pttActive = false;
  micEnable(false);
  for (int i = 0; i < 2; i++) sendUdp(frame("PTT", ++ctr, "|0"));
}

// =====================================================================================
//  Setup / loop
// =====================================================================================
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

void printStatus() {
  Serial.printf("Wi-Fi %s  LoRa %s  IMU %s  cal %s  GPS %s (%u sats)  PTT %s\n",
                WiFi.status() == WL_CONNECTED ? WiFi.localIP().toString().c_str() : "down",
                loraOk ? "ok" : "FAIL", imuOk ? "ok" : "FAIL", cal.valid ? "yes" : "NO",
                haveFix() ? "fix" : "no fix", (unsigned)gps.satellites.value(), pttActive ? "on" : "off");
}

void setup() {
  Serial.begin(115200);
  delay(500);
  pinMode(PIN_SOS, INPUT_PULLUP);
  pinMode(PIN_PTT, INPUT_PULLUP);
  pinMode(PIN_VIB, OUTPUT);
  digitalWrite(PIN_VIB, LOW);
  btnSos.stable = btnSos.lastRaw = digitalRead(PIN_SOS);
  btnPtt.stable = btnPtt.lastRaw = digitalRead(PIN_PTT);   // held at power-on = recalibrate, not a press
  ctr = esp_random() & 0x3FFFFFFF;     // random start so a reboot never reuses recent counters

  gpsSerial.begin(9600, SERIAL_8N1, GPS_RX_PIN, GPS_TX_PIN);
  setupLora();
  setupSpeaker();
  setupMic();

  imuOk = mpuInit();
  if (!imuOk) Serial.println("MPU6050 not found - check SDA GPIO1 / SCL GPIO2. Fall detection is OFF.");
  loadCal();
  if (imuOk) {
    bool force = digitalRead(PIN_PTT) == LOW;           // PTT held while powering on = recalibrate
    if (!cal.valid || force) {
      vibrate(1, 500, 0);
      uint32_t t = millis(); while (millis() - t < 800) { vibTick(); delay(5); }
      bool ok = calibrate();
      if (ok) vibrate(2, 150, 150); else vibrate(5, 80, 80);
    }
    xTaskCreatePinnedToCore(imuTask, "imu", 6144, nullptr, 3, nullptr, 1);
  }

  WiFi.mode(WIFI_STA);
  WiFi.setSleep(false);                  // modem sleep delivers packets in bursts, which breaks up streamed audio
  WiFi.setAutoReconnect(true);
  WiFi.begin(WIFI_SSID, WIFI_PASS);
  Serial.print("Joining Wi-Fi \"PanicHat\"");
  uint32_t t0 = millis();
  while (WiFi.status() != WL_CONNECTED && millis() - t0 < 15000) { delay(300); Serial.print("."); vibTick(); }
  Serial.println();
  if (WiFi.status() == WL_CONNECTED) Serial.printf("Connected. S3 IP: %s\n", WiFi.localIP().toString().c_str());
  else Serial.println("Not connected yet - will keep trying. LoRa still works.");

  udp.begin(HAT_PORT);
  Serial.println("Hat ready. Serial: C calibrate | D debug stream | S test SOS | F test FALL | T speaker tone | M mic level | G GPS | R status");
  printStatus();
}

void loop() {
  uint32_t now = millis();

  if (!wsStarted && WiFi.status() == WL_CONNECTED) {
    wsIn.begin(); wsIn.onEvent(onWsIn);
    wsMic.begin(); wsMic.onEvent(onWsMic);
    wsStarted = true;
    Serial.println("Voice in:  ws://" + WiFi.localIP().toString() + ":81/audio");
    Serial.println("Voice out: ws://" + WiFi.localIP().toString() + ":82  (while PTT is held)");
  }
  if (wsStarted) { wsIn.loop(); wsMic.loop(); }

  // GPS
  while (gpsSerial.available()) gps.encode(gpsSerial.read());
  if (gps.location.isValid() && gps.location.isUpdated()) {
    fixLat = gps.location.lat(); fixLon = gps.location.lng(); fixAt = now ? now : 1;
  }
  if (now - lastGpsLog >= 15000) {
    lastGpsLog = now;
    if (haveFix()) Serial.printf("GPS fix %.6f, %.6f (%u sats)\n", fixLat, fixLon, (unsigned)gps.satellites.value());
    else Serial.printf("GPS: no fix yet (%u sats, %lu chars received)\n", (unsigned)gps.satellites.value(), (unsigned long)gps.charsProcessed());
  }

  // buttons
  if (readBtn(btnSos, now) == -1) { startAlert("SOS"); vibrate(1, 60, 0); }   // immediate, no delay or confirmation
  int p = readBtn(btnPtt, now);
  if (p == -1) pttPress(); else if (p == 1) pttRelease();

  // fall detected by the IMU task
  if (fallFlag) {
    fallFlag = false;
    Serial.printf("FALL detected, peak %.1f g\n", (float)fallPeak);
    startAlert("FALL", fallPeak);
    fallCancelUntil = now + FALL_CANCEL_MS;
    vibrate(4, 150, 100);                // "press PTT within 30 s if you're OK"
  }
  if (calResult != 0) {
    if (calResult > 0) vibrate(2, 150, 150); else vibrate(5, 80, 80);
    calResult = 0;
  }

  alertTick();

  // periodic reports
  if (now - lastHb >= HB_EVERY_MS) { lastHb = now; if (WiFi.status() == WL_CONNECTED) sendHeartbeat(false); }
  if (loraOk && now - lastLoraHb >= HB_LORA_EVERY_MS) { lastLoraHb = now; sendHeartbeat(true); }
  if (now - lastPos >= POS_EVERY_MS) { lastPos = now; sendPosition(false); }
  if (loraOk && now - lastLoraPos >= POS_LORA_EVERY_MS) { lastLoraPos = now; sendPosition(true); }

  pollUdp();
  pollLora();
  micStreamTick();
  vibTick();

  // serial commands
  if (Serial.available()) {
    char c = toupper(Serial.read());
    if (c == 'C') { if (imuOk) { calReq = true; vibrate(1, 500, 0); } else Serial.println("IMU not available"); }
    else if (c == 'D') { debugStream = !debugStream; Serial.println(debugStream ? "debug stream on" : "debug stream off"); }
    else if (c == 'S') startAlert("SOS");
    else if (c == 'F') { startAlert("FALL", 9.9f); fallCancelUntil = now + FALL_CANCEL_MS; }
    else if (c == 'T') speakerTest();
    else if (c == 'M') micTest();
    else if (c == 'G') printStatus();
    else if (c == 'R') printStatus();
  }
  static uint32_t lastDbg = 0;
  if (debugStream && now - lastDbg >= 100) {
    lastDbg = now;
    Serial.printf("g=%.2f gyro=%.0f state=%d\n", (float)liveG, (float)liveGyro, (int)fallState);
  }
}
