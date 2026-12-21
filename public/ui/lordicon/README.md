# CRM-MOTION-21 | Lordicon

Individual free Lottie exports from [Lordicon](https://lordicon.com/icons) for use in the CRM. Keep the [credit](https://lordicon.com/docs/license/attribution) in the shared footer. [Free license](https://lordicon.com/docs/license/free).

Local asset | Original export | SHA-256
---|---|---
search.json | wired-outline-19-magnifier-hover-spin.json | 6341891b2e9ac59afbc2771aef226168c96e39e45ea0502a7016ec194d9ffd4a
user.json | wired-outline-21-avatar-hover-jumping.json | e1e872d7a902f86b4160f1fbed4d400cde28d19b1b698b30886b567a893427cd
clock.json | wired-outline-45-clock-hover-pinch.json | 0f4df1605dfccb4907cfd6070db3c0c307254e132ea3c460af31a788c5dfcd27
home.json | wired-outline-63-home-hover-3d-roll.json | 66247b590025236ab998c4b8c0fe8a95b35e02874a9ed1ba7f908dd0f1738b42
lock.json | wired-outline-94-lock-hover-locked.json | 648acfe9559914c90f6247b9f74f75441a44d7468aed243969a6f42af45c5c8f
folder.json | wired-outline-120-folder-hover-adding-files.json | 0287b16cb839a9ba248bbdac5ee5879a45d8865a961d6b4e640d761cbc4b835e
calendar.json | system-outline-364-calendar-dots-hover-pinch.json | 4fbac11b2ba89bf25afbe189b7aca39198150406ee9e2f6d3a908540f13ffe5d
bell.json | wired-outline-3095-mail-open-bell-hover-pinch.json | ceeaa4ca73a5c2aafaecffa2d24eaab1110a42a23a6dbc58b9496afdbff594f6
checklist.json | system-outline-56-file-text-hover-pinch.json | 4dff1a38d977c07b814db45723abac2e30e41853dcc07c30eed6350ccb830648
chart.json | wired-outline-153-bar-chart-vertical-grow-hover-pinch.json | 91d533d207e849d4a638da0a4d53b5e181417feffd31cd018a4783df23ae1493
finance.json | system-outline-392-credit-card-back-hover-pinch.json | 089c2d01c1f227687327dcb99bf80257a8d206837b6f4316ee63c92c69a676f6
alert.json | wired-outline-1140-warning-triangle-hover-enlarge.json | ccf15e27346dd5a16613dc952159587f091d38d0de566e86957600eef6ec99a6
mail.json | wired-outline-1141-email-circle-hover-rotation.json | 55e687b3221f787b15e8db0ac82dd8bd0c57667f3b47abf8b877aeaf9f797d7f
table.json | system-outline-1387-grid-columns-hover-pinch.json | da3d6e5c5a8655115ce0facae6679eec4d170bdb2d01d9fec5be4c029885210e
logout.json | system-outline-1725-person-exit-hover-pinch.json | 29d81dc2a27c61698ea7c5c4ce3282a93bdd67c0d9612b17a120d2eb42aef428

## CRM-ICONS-21 | Heavier strokes

The files above stay the original exports (the hashes are checked by `VuexyWorkspacePresentationTest`). `public/js/workspace-motion.js` thickens a parsed copy at load time: strokes become 8% of the canvas (wired 12/430 and system 15/240 are too thin at 20px), and the filled system outlines (calendar, checklist, finance, table) get a stroke of their own colour. Lordicon players are not created inside table bodies; repeated row actions keep the heavier Tabler glyph and its CSS gesture. No further free exports were added, so every other control uses the heavier local Tabler glyph (`public/css/workspace-icons.css`) with a one-shot CSS gesture.
