# Date and time picker assets (V5-PICKERS-31)

Taken from the owner's purchased Vuexy 10.12.1 package,
`html-version/Bootstrap5/full-version/assets/vendor/libs/flatpickr/`. Only these two files are used; no Vuexy demo
bundle, page script or CDN is loaded.

| File | Source | Licence | SHA-256 |
| --- | --- | --- | --- |
| flatpickr.css | Vuexy skin `flatpickr.css`, copied unchanged | Vuexy licence purchased from Envato (`Licensing/License.txt`, CSS and design part) | 2d510242aeb5738cb13fe4ba5f9e709322a14fcebb87795a2973dee1ece48f9c |
| flatpickr.js | flatpickr v4.6.13 dist, as embedded in Vuexy `flatpickr.js` | MIT, see `LICENSE` | 7cba486e526ae8bd4ca1d29bb7388860b031351e93b792b27c0d546e8474da3f |

The Vuexy `flatpickr.js` (SHA-256 f114574fe484754d287959931c4fa25147e71bad7d79153bf48a89eb696f6ccb) is a webpack
development build that runs the library through `eval()`. The flatpickr source was decoded unchanged from that bundle
so no `eval()` ships, and only the UMD wrapper that webpack had rewritten was restored to flatpickr's standard
browser/CommonJS/AMD guard. Trailing whitespace was removed. LICENSE was checked against package/LICENSE.md from flatpickr 4.6.13 on npm.

The Caesar brand layer lives separately in `public/css/caesar-pickers.css`, and the behaviour in
`public/js/caesar-pickers.js`.
