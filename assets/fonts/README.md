# Bundled fonts

## Press Start 2P

- File: `press-start-2p.woff2`
- Designer: Cody "CodeMan38" Boisclair (The Press Start 2P Project Authors)
- Source: https://github.com/google/fonts/tree/main/ofl/pressstart2p (as published on Google Fonts)
- Licence: SIL Open Font License 1.1, see `press-start-2p-OFL.txt` (GPL compatible)
- Use: short pixel signposts on the settings screen only (8px). Embedded as a data URI in `assets/src/css/_arc-theme.scss` (the build cannot copy a relative font file without a webpack change), so it always loads with the plugin's own stylesheet, with `font-display: swap`. This file is the source for that embed; if it fails to load, the text falls back to the system monospace font and still reads correctly.

Readme credit line: "Press Start 2P by Cody Boisclair, SIL Open Font License 1.1."
