<img src=".github/logo.png" align="right" width="128" alt="VanillaVillagers logo">

# VanillaVillagers

[![Build](https://github.com/newlandpe/VanillaVillagers/actions/workflows/build.yml/badge.svg)](https://github.com/newlandpe/VanillaVillagers/actions/workflows/build.yml)

A PocketMine-MP 5.x plugin that populates newly generated CubiomesGenerator villages with Bedrock villagers. Residents use biome-specific outfits, find nearby beds and workplaces, trade profession-specific offers, and include villagers and zombie villagers from village templates.

> [!NOTE]
> **Why This Plugin Exists**
>
> `VanillaVillagers` is intended for PocketMine-MP 5.x and forks such as Axolotl-PM that do not implement vanilla villager AI, professions, or trading out of the box. Unlike standalone gameplay workarounds, it is also specifically integrated with `CubiomesGenerator`'s village generation — even if native vanilla villagers are eventually added to the server core, they will not automatically bind to `CubiomesGenerator` village templates, biome outfits, or abandoned-village resident spawns.

## Features

- **Village Population:** Spawns residents from village template data when CubiomesGenerator populates a new chunk. Existing chunks are not modified.
- **Biome Outfits:** Uses the villager outfit stored in the Java Edition village template for plains, desert, jungle, savanna, snowy, swamp, and taiga villages.
- **Professions & Workplaces:** Supports all 13 standard professions and nitwits. Untraded adults can take a nearby available profession by finding its workstation.
- **Beds & Daily Behavior:** Residents can claim nearby beds, seek their bed at night, and look for their workplace during the day.
- **Trading:** Right-click an employed adult villager to open Bedrock’s native merchant screen with two profession-specific offers. Recipe requests are checked on the server, which validates payment, inventory capacity, and remaining stock before completing a trade.
- **Babies & Abandoned Villages:** Preserves baby age and zombie-villager data supplied by village templates.

## Requirements

- PocketMine-MP 5.x or a compatible Axolotl-PM build.
- [CubiomesGenerator](https://github.com/newlandpe/CubiomesGenerator) with a vanilla Java Edition datapack containing village structure templates in `plugin_data/CubiomesGenerator/datapack/`.

## Installation

Install VanillaVillagers on your PocketMine-MP server by following these steps:

1. Download `VanillaVillagers.phar` from the [Build workflow artifacts](https://github.com/newlandpe/VanillaVillagers/actions/workflows/build.yml) or the [Releases page](https://github.com/newlandpe/VanillaVillagers/releases).
2. Place `VanillaVillagers.phar` in the server's `plugins/` directory.
3. Install CubiomesGenerator and its Java Edition datapack.
4. Restart the server. Villagers spawn as new village chunks are generated.

## Integration test

The server probe in `tests/probe/` checks resident spawn events, entity NBT persistence, profession workstations, and trade inventory exchanges. It is intended to run alongside CubiomesGenerator on a disposable test world with a Java Edition datapack.

## Contributing

Contributions are welcome and appreciated! Here's how you can contribute:

1. Fork the project
2. Create your feature branch (`git checkout -b feature/AmazingFeature`)
3. Commit your changes (`git commit -m 'Add some AmazingFeature'`)
4. Push to the branch (`git push origin feature/AmazingFeature`)
5. Open a Pull Request

Please make sure to update tests as appropriate and adhere to the existing coding style.

## License

This project is licensed under the CSSM Unlimited License v2.0 (CSSM-ULv2). Please note that this is a custom license. See the [LICENSE](LICENSE) file for details.
