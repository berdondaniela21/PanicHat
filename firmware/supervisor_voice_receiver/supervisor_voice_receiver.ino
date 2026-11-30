#include <SPI.h>
#include <LoRa.h>

// ESP32-C3 SuperMini pin assignments
#define LORA_SCK   4
#define LORA_MISO  5
#define LORA_MOSI  6
#define LORA_CS    7
#define LORA_RST   3
#define LORA_DIO0  2

#define LORA_FREQ 433E6

void setup() {
  Serial.begin(115200);
  delay(1000);

  SPI.begin(LORA_SCK, LORA_MISO, LORA_MOSI, LORA_CS);

  LoRa.setPins(LORA_CS, LORA_RST, LORA_DIO0);

  Serial.println("PanicHat C3 Gateway LoRa Test");

  if (!LoRa.begin(LORA_FREQ)) {
    Serial.println("LoRa initialization FAILED!");
    while (true) delay(1000);
  }

  LoRa.setTxPower(10);
  LoRa.setSpreadingFactor(7);
  LoRa.setSignalBandwidth(125E3);
  LoRa.setCodingRate4(5);
  LoRa.enableCrc();

  Serial.println("LoRa initialized successfully.");
}

void loop() {

  int packetSize = LoRa.parsePacket();

  if (packetSize) {
    String message = "";

    while (LoRa.available()) {
      message += (char)LoRa.read();
    }

    Serial.print("Received: ");
    Serial.println(message);

    Serial.print("RSSI: ");
    Serial.println(LoRa.packetRssi());

    Serial.print("SNR: ");
    Serial.println(LoRa.packetSnr());

    // Send acknowledgment
    String response = "ACK_" + message;

    LoRa.beginPacket();
    LoRa.print(response);
    LoRa.endPacket();

    Serial.print("Sent: ");
    Serial.println(response);
  }
}
