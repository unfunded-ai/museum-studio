# Third-party material in Museum.Studio

Everything in the app that was not written from nothing for this project: what it is, where it came from, its licence, what the licence asks for, where it sits, and how much of it is still theirs.

Checked on 10 December 2026. Licences were read from each item's own licence file unless a line says otherwise. Where something is not known, it says "not known".

## The short answer

- **GPL or AGPL:** none found.
- **"Non-commercial only" material from others:** none found.
- **One piece of code came from GitHub:** the website editor is built on Puck, an open-source editor (MIT licence), with the libraries Puck needs. It is used as it is, not rewritten.
- **No other copied or adapted code was found.** No outside PHP library is installed. No file carries another author's header, and the project notes name no other source.
- **Not known (see the last section):** where most of the small line icons were first drawn, and where the list of country names was taken from.
- **Licence texts** that must travel with the app are in the `licenses` folder.

## 1. Code libraries

All of these are parts of the website editor. They are built into two files: `public/assets/microsite-editor.js` and `public/assets/microsite-editor.css`. The source that uses them is in `frontend/microsite/`. They are untouched: the build tool packs them as they are. The app's own part is the editor setup in `frontend/microsite/*.jsx` and `*.mjs`.

113 packages in all. The full list, with version and licence text for each, is in `licenses/website-editor-libraries.txt`. The main ones:

| Library | Version | From | Licence | What it asks |
|---|---|---|---|---|
| Puck (`@puckeditor/core`) | 0.23.0 | https://github.com/puckeditor/puck | MIT. The package ships no licence file; its README says "MIT © The Puck Contributors" | Keep the copyright line and the licence text |
| React, React DOM, Scheduler | 19.2.8, 19.2.8, 0.27.0 | https://react.dev | MIT | Same |
| Tiptap (22 packages) | 3.31.3 | https://tiptap.dev | MIT | Same |
| ProseMirror (13 packages) | various | https://prosemirror.net | MIT | Same |
| dnd kit (7 packages) | 0.4.0 | https://dndkit.com | MIT | Same |
| Radix UI (21 packages) | various | https://www.radix-ui.com | MIT | Same |
| Floating UI (4 packages) | various | https://floating-ui.com | MIT | Same |
| TanStack Virtual (2 packages) | 3.14.11, 3.17.9 | https://tanstack.com/virtual | MIT | Same |
| Zustand | 5.0.15 | https://github.com/pmndrs/zustand | MIT | Same |
| Lucide React (inside Puck) | 0.468.0 | https://lucide.dev | ISC | Keep the copyright line and the licence text |
| classnames, css-box-model, uuid (inside Puck) | not known | npm | MIT | Same |
| entities | 7.0.1 | npm | BSD-2-Clause | Keep the copyright line and the licence text |
| flat | 5.0.2 | npm | BSD-3-Clause | Same, and do not use the authors' names to promote the app |
| tslib | 2.8.1 | npm | 0BSD | Nothing |
| The other small helpers | see the full list | npm | MIT | Keep the copyright line and the licence text |

Licence count across the 113 packages: 109 MIT (Puck among them, by its README), 1 ISC, 1 BSD-2-Clause, 1 BSD-3-Clause, 1 0BSD.

**PHP:** no outside PHP library is installed or copied in. The app uses only what comes with PHP itself.

**Python:** two small helper scripts in `public/app/` use only what comes with Python itself.

## 2. Code copied or adapted from elsewhere

- **The website editor** (Puck), as above. Named in the project's own build brief with its GitHub address. Used as a library, not copied and changed.
- **Nothing else found.** How it was checked: every file was searched for licence headers, copyright lines, "adapted from", "based on", "ported from" and web addresses of code hosts; the project notes of the earlier product were searched the same way. The rest of the code was written for this project by AI coding assistants under the owner's direction.
- Honest limit: this proves that nothing is marked as copied. It cannot prove that no passage resembles code that exists somewhere in public.

## 3. Fonts

| Font | From | Licence | Where | Still theirs? |
|---|---|---|---|---|
| Inter | https://rsms.me/inter/ · The Inter Project Authors | SIL Open Font License 1.1 | `public/assets/studio-logo-inter.woff2` (the whole font), `public/assets/fonts/museum-studio-wordmark.woff2` (cut down to the letters of "Museum.Studio"), and one copy inside `public/unavailable.html` | Unchanged, apart from the cut-down copy |
| Inter, Source Code Pro, Newsreader | Google Fonts | Google Fonts lists all three under the SIL Open Font License 1.1 | Not included in the app. The pages ask Google for them when they open | Not included |
| DM Sans, Manrope, Outfit, Source Sans 3, Jost, Libre Baskerville, Cormorant Garamond, Lora, Playfair Display | Google Fonts | Google Fonts lists every one of them under the SIL Open Font License 1.1 | The fonts an artist can choose for their website (`public/app/microsite_data.php`, `microsite_font_choices()`). Not included in the app: the website asks Google for the chosen font when a page opens (`public/app/microsite_design.php`) | Not included |
| IBM Plex Mono, Helvetica, Arial, Georgia | - | - | Only named in styles as a fallback, or a font the visitor's own computer already has. No file is included | Not included |

What the Open Font License asks: keep the copyright line and the licence text with the font. Done: `licenses/Inter-OFL-1.1.txt` and `public/assets/fonts/Inter-LICENSE.txt`.

## 4. Icons

The app draws 85 small line icons directly in its code (most in `public/studio/index.php` and `public/app/modules.php`). The project's style guide says their shapes were copied from the approved design file.

All 85 were compared with six well-known free icon sets (Lucide, Feather, Tabler, Heroicons, Phosphor, Bootstrap Icons).

| Result | Count | Which |
|---|---|---|
| Same drawing as a Lucide icon | 9 | check, chevron-left, chevron-right, chevron-down, history (rotate), users, user (with a mark), log-in, and one arrow |
| Same drawing as a Feather icon | 2 | the two halves of "link" |
| Partly the same | 3 | help-circle (Feather), a mail envelope, an upload tray |
| No match in the six sets | 71 | Drawn for this app while it was built. The project's own work |

- Lucide: https://lucide.dev · ISC licence, with a part under MIT from Feather. Asks: keep the copyright line and the licence text. Done: `licenses/Lucide-ISC.txt`.
- Feather: https://feathericons.com · MIT. Asks the same. Done: `licenses/Feather-MIT.txt`.
- Whether those 11 were taken from the sets or simply drawn alike is not known. They are credited either way.
- The Museum.Studio logo mark and the app icons are the project's own work.

## 5. Pictures

| What | Where | Source | Licence |
|---|---|---|---|
| The "Alex Rowan" sample artworks and room views (96 files) | `public/assets/signup-samples/` | Made with ChatGPT image generation for this project. The sample website's portrait, studio and exhibition pictures say "AI-generated" in their captions and descriptions (the website drafts in `public/app/signup-samples.json`). The 20 sample artworks are marked as samples in the app (`is_sample`): they cannot issue certificates, invoices or receipts, and they are not presented as anyone's real work | OpenAI's terms give the rights in the output to the user. Not human-made art, and must not be presented as such |
| Screenshots of the app's own website designs (5 files) | `public/assets/` | Own work | Same licence as the code |
| Placeholder shapes (4 files) | `public/assets/` | Own work | Same licence as the code |
| Logo, app icons, sharing image (7 files) | `public/` | Own work (the Museum.Studio logo kit) | Same licence as the code |

The full file-by-file list is in `LICENSES-ASSETS.md`. There are no sounds and no videos in the app.

The sample people, messages and texts were written for this project. The names are made up.

## 6. Data from others

| Data | Where | Source | Licence | Still theirs? |
|---|---|---|---|---|
| Euro exchange rates | Fetched by the optional script `public/app/refresh_reference_rates.php`. Nothing is stored in the code | European Central Bank, https://www.ecb.europa.eu/stats/eurofxref/eurofxref-daily.xml | No licence file. The ECB's website terms ask that it be named as the source when its figures are passed on, and say the rates are for information only | Their figures, used unchanged |
| List of official US state tax web pages | `public/app/tax/government_tax_source_registry.php` | Compiled for this project from the states' own websites | Plain facts (names and addresses). No licence found, none needed for facts | Own compilation |
| Country codes and country names | `public/app/studio_tax_profile.php` | Codes are the ISO 3166 standard. The names are the plain English names of the countries | Plain facts (codes and names). No licence needed for facts | Facts only |
| Time zones | Built into PHP | IANA time zone database, through PHP | Public domain | Unchanged |
| Notes on describing art, used by the AI writing engine (switched off) | `public/app/artwork_ai_knowledge.php` | Written for this project after reading public pages of MoMA, the Getty, the Smithsonian and the V&A. The project record lists the pages | Own words | Only the ideas |
| Column names of other catalog products' export files | `public/app/import_provider_contract.php` | Artwork Archive, Artlogic, ArtCloud, Art Galleria, Arternal, ArtBinder, Artsystems, CatalogIt, GYST, Masterpiece Manager, scan.art, Shopify, Squarespace, Wix, WooCommerce | Names of columns are facts. No code or text of theirs is included. Their names are their trademarks | Only the facts |

## 7. Outside services the app can call

| Service | When | What is sent |
|---|---|---|
| Google Fonts | Every page of the studio and of the artist's website | The visitor's browser asks Google for the fonts |
| PayPal | Only when the artist has connected PayPal | The order, to take payment |
| support.museum.studio | When the artist opens Help, or searches in the studio. The app fetches the list of help guides and searches it on the artist's own host | Nothing. The search words stay in the studio |
| unfunded.ai | Only as links (license page, credit) | Nothing |
| European Central Bank | Only if the artist sets up the optional rates script | Nothing personal |
| Resend or Postmark | Only if the artist adds a key for one of them. Otherwise email goes through the web host | The email |
| OpenAI | Never in this version. The AI writing engine is switched off | Nothing |
| UPS, FedEx, DHL, USPS, social networks | Only as links the artist or a collector may click | Nothing |

## 8. Tools used to build and test, not part of the app

esbuild 0.28.2 (MIT) packs the website editor. The browser tests are written for Playwright. Neither is included in the download.

## 9. The app's own licence

PolyForm Noncommercial License 1.0.0, from https://polyformproject.org/licenses/noncommercial/1.0.0, with one added permission for artists. See `LICENSE`.

## 10. Not known

1. **The exact versions** of three small libraries that Puck carries inside its own built files: classnames, css-box-model (Puck 0.23.0 asks for ^1.2.1) and uuid. All three are MIT in every release, so the licence is clear either way; their MIT notice is covered by `licenses/website-editor-libraries.txt`.
2. **The Google-hosted fonts' own licence files** were not read, because the fonts are not included in the app.
