# Marketing

## Screenshots for Figma

1. `./shoot-screens.sh` (or `./shoot-screens.sh iphone|ipad|mac`) shoots the native app's screens into
   `screenshots/<device>/<screen>.png`: debug build, sample "Woman by a white wall", 8 colours,
   Simplify 0, Details 5 (medium), the paint box of a fresh install, full version.
   - iPhone 17 Pro Max (1320 x 2868), iPad Pro 13" in landscape (2752 x 2064), Mac window (2560 x 1720).
   - The simulators are driven by a UI test in `shooter/` (it turns the iPad, which `simctl` cannot).
   - The Mac build is signed ad hoc, without entitlements, so it needs no provisioning profile.
2. In Figma (desktop app): Plugins > Development > Import plugin from manifest... > `figma-plugin/manifest.json`.
3. Open the file to fill, run the plugin, choose the folder `screenshots`, "Create frames".

The plugin makes one section per device with six frames (1a photo, 1b simplified, 2 palette and mix,
3 settings, 4a paint box, 4b library), each with a headline, a subline and the screenshot. A second run
replaces the sections of the first. Frame sizes are the App Store sizes: iPhone 6.9" 1320 x 2868,
iPad 13" 2752 x 2064, Mac 2880 x 1800. The texts are in `SCREENS` in `figma-plugin/code.js`.

| Screen | Launch arguments (besides `-snapshot -pro -sample 6 -colours 8`) |
|---|---|
| 1a-photo | `-view original` |
| 1b-simplified | `-view mixed` |
| 2-mix | `-view mixed -screen mix` (colours card, first colour mixed from 2+ paints selected) |
| 3-settings | `-view mixed -screen settings` |
| 4a-paintbox | `-screen paintbox` |
| 4b-library | `-screen addcolour` |
