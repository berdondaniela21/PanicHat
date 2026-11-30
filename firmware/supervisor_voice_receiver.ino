/*
  PanicHat supervisor microphone -> ESP32-S3 speaker receiver
  WebSocket: ws://<ESP32-IP>:81/audio
  Receives binary signed 16-bit little-endian PCM, 16 kHz, mono.
  Output: MAX98357A I2S amp on BCLK=GPIO4, WS=GPIO5, DIN=GPIO6.

  Library dependency: WebSockets by Markus Sattler (arduinoWebSockets).
  Board: ESP32-S3 N16R8, Arduino-ESP32 core 3.x.
*/
#include <WiFi.h>
#include <WebSocketsServer.h>
#include "driver/i2s_std.h"

const char* WIFI_SSID = "YOUR_WIFI_NAME";
const char* WIFI_PASSWORD = "YOUR_WIFI_PASSWORD";

static constexpr int I2S_BCLK = 4;
static constexpr int I2S_WS   = 5;
static constexpr int I2S_DOUT = 6;
static constexpr uint32_t SAMPLE_RATE = 16000;

WebSocketsServer webSocket(81);
i2s_chan_handle_t txHandle = nullptr;
volatile uint32_t receivedPackets = 0;
volatile uint32_t receivedBytes = 0;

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

void onWebSocketEvent(uint8_t clientNum, WStype_t type, uint8_t* payload, size_t length) {
  switch (type) {
    case WStype_CONNECTED:
      Serial.printf("Browser connected: client %u\n", clientNum);
      break;
    case WStype_DISCONNECTED:
      Serial.printf("Browser disconnected: client %u\n", clientNum);
      break;
    case WStype_BIN: {
      if (!txHandle || length < 2) break;
      const int16_t* mono = reinterpret_cast<const int16_t*>(payload);
      size_t samples = length / sizeof(int16_t);
      static int16_t stereo[4096]; // up to 2048 mono samples per WebSocket frame
      if (samples > 2048) samples = 2048;
      for (size_t i = 0; i < samples; i++) {
        stereo[i * 2] = mono[i];
        stereo[i * 2 + 1] = mono[i];
      }
      size_t written = 0;
      i2s_channel_write(txHandle, stereo, samples * 2 * sizeof(int16_t), &written, portMAX_DELAY);
      receivedPackets++;
      receivedBytes += length;
      break;
    }
    default:
      break;
  }
}

void setup() {
  Serial.begin(115200);
  delay(300);
  setupI2S();

  WiFi.mode(WIFI_STA);
  WiFi.begin(WIFI_SSID, WIFI_PASSWORD);
  Serial.print("Connecting to Wi-Fi");
  while (WiFi.status() != WL_CONNECTED) {
    delay(400);
    Serial.print(".");
  }
  Serial.println();
  Serial.print("ESP32 IP: ");
  Serial.println(WiFi.localIP());
  Serial.println("WebSocket endpoint: ws://<ESP32-IP>:81/audio");

  webSocket.begin();
  webSocket.onEvent(onWebSocketEvent);
  Serial.println("Supervisor audio receiver ready.");
}

void loop() {
  webSocket.loop();
  static uint32_t lastReport = 0;
  if (millis() - lastReport >= 3000) {
    lastReport = millis();
    Serial.printf("Received: %lu packets, %lu bytes\n",
                  (unsigned long)receivedPackets, (unsigned long)receivedBytes);
  }
}
