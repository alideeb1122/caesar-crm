# لوحة مهام التعاون

هذه اللوحة هي المرجع الوحيد لتوزيع المهام بين Codex وClaude ومنع تداخل العمل.

## المهمة التالية

S-02-LIVE1-UPGRADE: Codex للتنفيذ وفق خطة Claude المقبولة في S02_LIVE1_REVIEW، Claude للمراجعة الثابتة. المسارات tools/deploy/TrustedActivation.php وbuild-trusted-bootstrap.php وREADME.md، tests/Feature/TrustedActivationTest.php وTrustedActivationBootstrapTest.php، وبطاقة LIVE1 والحالة والتحقق والتغييرات. قبول: تحديث current الموجود فقط من receipt صحيحة إلى release مراجع، حفظ النسخة/env وعدم DB/SMTP/حساب أو توسعةSSH، تبديل ذري ورفض residue/نفس المصدر، اختباراتLinux وفحوص ومراجعة قبل الأمر الحي. READY مدموجة PR32؛ حزمةbf7ec51 وصلت inbox received-not-activated، لا رفع مكرر. هذه البطاقة ليست منفذة بعد.

S-02-LIVE1-READY مقبولة على d57bec9: Claude بلا must-fix والثمانية ناجحة، MariaDB472/6963 قبل وبعد reset بلا skip في push/PR. PTY يغطي الوصول للسؤال والإيقاف دون حساب، لا فرع الإلغاء النهائي الصريح (O1 اختياري). تغيير S01_D4_DB1_REVIEW من بطاقة DB1 السابقة لتسجيل النتيجة الحية13جدولاً فقط. التالي upgrade ضمن خطة LIVE1؛ لا نشر أو SMTP أو حساب حي بعد.

S-02-LIVE1-READY: Codex ينفذ إزالة أقفال الجاهزية المؤقتة بعد AUTH المراجعة، Claude يراجع immutable commit وCI. المسارات BootstrapFirstOwner.php، DeliverFirstOwnerEmail.php، تعليق FirstOwnerEmailDelivery.php، FirstOwnerBootstrapTest.php، EmailDeliveryCommandTest.php وFirstOwnerEmailDeliveryTest.php لإثبات رفض log دون إرسال/تغييرoutbox، وS02_LIVE1_REVIEW/PROJECT_STATE/VERIFICATION/CHANGELOG. الخطة المسبقة مسجلة في S02_LIVE1_REVIEW. لا تغيير خدمة الدخول/TOTP أو env/unlock/حساب/SMTP حي في هذه البطاقة؛ لا نشر قبل upgrade مراجع. قبول: bootstrap TTY يصل لتأكيد القاعدة دون إنشاء عند إلغاء، pipe/noninteractive يرفضان، حدود عامل البريد ورفضlog دون side effects، اختبارات MariaDB ومراجعة Claude.

S-02-LIVE1: بطلب المالك 2026-10-03 تشغيل الأونر لايف على staging فقط. Codex ينفذ ويختبر ويسلم خطوات الطرفية، Claude يخطط ويراجع. المرحلة الحالية تخطيط ودمج UI3 المقبولة؛ مسارات التخطيط S02_LIVE1_REVIEW.md وPROJECT_STATE/TASK_BOARD/VERIFICATION. الاعتماديات DB1 فصل المستخدمين ونسخة خاصة وأول migrations، ثم تحديث release قائم (ACT1 يرفض current الموجود)، فتح readiness للبريد/bootstrap بعد المراجعة وتهيئة SMTP الخاصة، حساب المالك وتفعيل البريد/TOTP وتجربة الدخول. لا قراءة أسرار أو تعديل الأنظمة القديمة؛ لا تجاوز لقفل أو منح shell لمفتاح الرفع. قبول المهمة النهائي حساب حي يدخل لوحة الأونر المحمية، وليس preview. مسارات الكود تحدد في خطة Claude قبل التنفيذ.

S-02-UI3: متحققة على ad3b0df؛ Claude قبل إغلاق M1، وفحوص الكود الثمانية ناجحة، MariaDB470/6940 قبل وبعد reset في push/PR. PR31 مفتوح ولم يدمج أو ينشر. لا وظائف أعمال للصفحات الـ13 بعد؛ التالي تجهيز مهمة الحجوزات المستقلة، ولا يتطلب عرض الواجهة حساباً حياً. سطر الانتظار التالي تاريخي.

S-02-UI3: منفذة محلياً بعد قبول خطة Claude، بانتظار مراجعة الكود الثابت وCI/MariaDB. Codex على feature/s02-owner-workspace؛ المسارات والقبول في CLAUDE_S02_UI3_REVIEW.md. لوحة مشتركة و13 مساحة تنقل لا وظائف أعمال؛ لا migrations أو فتح auth gates أو حساب حي أو نشر غير مراجع. DB1 محفوظة ومؤجلة وليست شرطاً للمعاينة المحلية.

S-01-D4-DB1: Codex تجهيز/تحقق الإجراء وClaude مراجعة القراءة فقط قبل live migrations، المالك ينفذ طرفية cPanel. المسارات this card S01_D4_DB1_REVIEW.md وPROJECT_STATE/TASK_BOARD/VERIFICATION فقط، لا كود تطبيق أو توسعة SSH. القاعدة الصحيحة الفارغة مثبتة بصورة db:show؛ النسخ الخاص شرط قبل الجداول. لا Owner/SMTP/readiness بهذه الخطوة.

ACT1: Claude قبل الكود النهائي da4f81b بلا مانع؛ Codex تحقق Linux/CI الثمانية وMariaDB، يقفل رأس توثيق PR30 ثم يدمج ويسلم park-old المولد. لا تعديل SSH gate أو حساب حي، المسارات المسجلة فقط. التنفيذ الحي يحتاج نتيجة الطرفية من المالك ثم رفع آلي/manifest/install/HTTP/rollback؛ DB1 لاحقة. السطور أدناه تاريخية.

ACT1: Codex نفذ الأداة/المولد والاختبارات وفق الخطة المصححة المقبولة؛ Claude لمراجعة الكود الثابت وCI/Linux لازمان. لا تشغيل مولد على السيرفر أو upload بعد؛ لا fake auth ولا مهاجرات/SMTP/حساب حي. المسارات في البطاقة فقط، primary dirty محفوظة.

S-01-D4-ACT1: تخطيط وتنقيح فقط لدى Claude، Codex على feature/s01-trusted-activation من main838a2b4؛ المسارات في S01_D4_ACT1_REVIEW.md تحتاج قبول الخطة قبل الكود. فحص F0 من الطرفية مطلوب، وبوابة SSH لا تتوسع. PR28/29 مدموجتان؛ حساب/نشر حي غير منفذ.

D4-LANG: Claude قبل6e41b96، الثمانية ناجحة وبناء الحزمة نجح مع Linux273/1211 وMariaDB442/6333؛ Codex يقفل رأس توثيق PR29 ثم يدمج. D4 التالي تخطيط trusted-terminal دون توسيع SSH أو automatic migrations؛ موافقة مسار current/public محفوظة ولا تعني تشغيل حساب حي.

S-01-D4-LANG: Codex على feature/s01-release-translations من main0d86973، تصحيح تضمين lang فقط وفق S01_D4_TRANSLATIONS_REVIEW.md؛ Claude للمراجعة. AUTH8b-3 مدموجة PR28، حُذف remote المدموج فقط وحُفظ المحلي. لا بروتوكول نشر أو تبديل document root أو DB أو حساب حي هنا.

AUTH8b-3: كود a6c7b26 مقبول من Claude، I1–I4 مغلقة وCI الثمانية ناجحة؛ MariaDB442/6333 قبل وبعد reset. Codex يقفل توثيق PR28 ثم يدمج فقط بعد فحوص الرأس النهائي؛ N1/N2 ملاحظات اختيارية غير مانعة محفوظة في بطاقة المراجعة. التالي نشر مستقل مراجع؛ لا حساب حي أو فتح أعلام في هذه الشريحة.

AUTH8b-3: PR28 على a6c7b26 تعالج I1–I4؛ Claude يعيد مراجعة الرأس الثابت، Codex يتحقق من CI ويقفل التوثيق والدمج فقط بعد القبول. فحص متصفح شاشة الدخول والحماية تم؛ الدخول الكامل بMariaDB ضمن HTTP CI لا المتصفح المحلي. يليها نشر مستقل مراجع، ولا تغييرات حساب حي/أعلام هنا.

AUTH8b-3: جاهزة للتنفيذ ثم قيد تنفيذ Codex على feature/s02-owner-http، base625f272 بعد دمج PR27. Claude قبل تنقيح حماية staging للتفعيل أيضاً واستهلاك recovery عند cap. المسارات ومعايير القبول التفصيلية في CLAUDE_S02_AUTH8B3_REVIEW.md هي النطاق الملزم؛ Claude للمراجعة بعد التنفيذ. لا حساب حي أو نشر/SMTP/bootstrap هنا. أقدم الحالات التالية تاريخية.

AUTH8b-2: الكود 5866bcd مقبول من Claude، B1/I1–I5 مغلقة والفحوص الثمانية ناجحة؛ PR27 ينتظر فحوص الرأس التوثيقي والدمج. MariaDB394/5758 قبل وبعد reset بلا skip. AUTH8b-3 لدى Claude لتنقيح خطة الربط المتكامل؛ لا تنفيذ HTTP قبل دمج الخدمة وتسجيل النطاق النهائي. ما يلي سجل حالات أقدم.

AUTH8b-3 مسجلة كتخطيط قراءة فقط لدى Claude بينما PR27 AUTH8b-2 في الفحوص/المراجعة. المسارات التخطيطية CLAUDE_S02_AUTH8B3_REVIEW.md والحالة/المهام فقط؛ لا كود runtime قبل تحديد المسارات وقبول الخطة ودمج الخدمة. النطاق ربط التفعيل والدخول والجلسات ولوحة Owner الفعلية مع إدارة الجلسات والمتصفح والاسترداد ضمن القرارات، لا فتح bootstrap/SMTP أو نشر هنا.

AUTH8b-2 قيد تنفيذ Codex الآن بطلب المالك إكمال الدخول الفعلي ثم النشر دون الاكتفاء بمعاينة. Claude للمراجعة بعد الاختبارات ضمن المسارات السابقة، لا سؤال سياسة جديد. D4 تخطيط محفوظ للمرحلة التالية ولا يسبق ربط الدخول واللوحة.

S-01-D4: تخطيط نشر Staging بطلب المالك 2026-10-02؛ Claude للتخطيط القراءة فقط وCodex للفحص والتنفيذ بعد مراجعة الخطة. النطاق التخطيطي S01_D4_REVIEW.md وPROJECT_STATE.md وTASK_BOARD.md فقط، لا كود أو تعديل خادم بعد. القبول: تحديد أقل مسار لتشغيل main المراجع، بوابة الرفع الحالية وحدودها، تثبيت موثوق دون رفع يدوي للملفات، عزل الأسرار والقاعدة، فحص HTTP وrollback، وفصل النشر عن فتح حساب/SMTP/معاينة Owner. يلزم تسجيل مسارات الكود ومعاييرها قبل التنفيذ. AUTH8b-2 محفوظة دون تعديل نطاقها؛ التركيز الحالي فحص النشر.

D4: وصلت خطة Claude القراءة فقط، لكنها ليست قبول تنفيذ؛ يلزم تصحيح افتراضات inbox/القاعدة وتنقيح التفعيل/الرجوع. فحص SSH ناجح، HTTP ليس Laravel، وChrome غير متاح بسبب خطأ policy بعد محاولتين. بانتظار تحديد نشر الأساس فقط أو دخول Owner قبل التجربة، وتوفير cPanel الموثوق للتثبيت الأول؛ لا رمز بوابة أو خادم أو DB عُدل.

AUTH8b-2 جاهزة للتنفيذ وفق خطة Claude والمسارات المسجلة: جواب المالك مثبت في D-234 وأُغلق سؤال القفل. Codex للتنفيذ والاختبارات وClaude للمراجعة؛ لا كود دخول جديد بعد. أضيف DECISIONS إلى مسارات تحديث الموافقة لـD-234 فقط. حالة انتظار الجواب أدناه تاريخية.

AUTH8b-2 تخطيط فقط: Claude للتخطيط والمراجعة، Codex للتنفيذ اللاحق، base main 147af33 على feature/s02-owner-login؛ المسارات ومعايير القبول في CLAUDE_S02_AUTH8B2_REVIEW.md. Claude أغلق توضيح منفذ lock-onset ونطاق runtime؛ سؤال وحيد للمالك قبل الكود عن أثر قفل المحاولات على الجلسات الحالية، والاقتراح منع دخول جديد فقط. AUTH8b-1 مدموجة #26 وفحوص main الأربعة ناجحة وحذف remote المدموج فقط. لا PR مفتوح أو حساب حي/نشر؛ السطور التالية تاريخية.

AUTH8b-1 مقبولة ككود 0d83447 ومراجعة Claude بلا مانع في PR #26؛ MariaDB push/PR 321/4952 قبل وبعد reset بلا skip. ينتظر الرأس التوثيقي النهائي والدمج. app/Identity/FirstOwnerActivation.php واختباراته وفلترا CI والتوثيق المسجل فقط؛ لا HTTP أو جلسة أو بوابات حية. مرجع المسارات CLAUDE_S02_AUTH8B1_REVIEW.md؛ مرحلة التخطيط التالية تاريخية.

S-02-AUTH8b-1 مسجلة: Claude خطط وقبل، Codex للتنفيذ والاختبارات والتوثيق، Claude لمراجعة الرأس الثابت. Base main f74a611 بعد دمج #25؛ الفرع feature/s02-owner-activation. النطاق والمسارات ومعايير القبول في CLAUDE_S02_AUTH8B1_REVIEW.md: خدمة تفعيل Owner الذرية واختباراتها فقط، لا HTTP أو جلسة أو بوابات حية؛ لم يبدأ كودها بعد. AUTH8b-0 مدموجة وحذف remote المدموج فقط؛ لا PR مفتوح عند التحقق. العبارات التالية تاريخية.

AUTH8b-0 مقبولة ككود ba6bdf2 ومراجعة Claude بلا مانع في PR #25: MariaDB 294/4585 قبل وبعد reset و43/257 لإعادة إنشاء السجلين بلا skip. ينتظر الرأس التوثيقي النهائي ثم الدمج؛ التالي بطاقة ربط التفعيل والدخول والجلسات، لا الأقسام أو النشر. المسارات في CLAUDE_S02_AUTH8B0_REVIEW.md، base cfa59d6؛ لا حساب active أو فتح بوابات أو سؤال مالك جديد. AUTH8a مدموجة. أوصاف المرشحات التالية تاريخية.

AUTH8a مقبولة ككود c834948 بعد إغلاق Claude I1/I2 ونجاح الفحوص الثمانية؛ PR #24 ينتظر رأس التوثيق ثم الدمج. AUTH8b انتهى تخطيطها فقط، لا تنفيذ: سجل audit_events وuser_status_changes مطلوب قبل التفعيل الذري، وقرارات المالك معتمدة D-231/D-232/D-233. المرجع AUTH8B أدناه. أوصاف التخطيط الأقدم التالية تاريخية.

AUTH8b تخطيط فقط لدى Claude بالتوازي مع إغلاق AUTH8a: مرجع CLAUDE_S02_AUTH8B_REVIEW.md، المالك Claude للتخطيط وCodex للتنفيذ اللاحق. المسارات الحالية محصورة في المرجع/الحالة/المهام وDECISIONS لتسجيل موافقة المالك D-231/D-232/D-233 فقط حتى قبول قائمة التنفيذ؛ لا تعديل migration AUTH8a أو منح دخول/فتح بوابات أو سياسة أخرى. الغاية ربط دخول الأونر والجلسات كاملة لا استحداث نطاق أقسام جديد.

S-02-AUTH8: قيد التخطيط لدى Claude؛ Codex ينفذ ويختبر بعد قبول الخطة. AUTH7 مدموجة #23 على main 7d0af0a؛ الفرع feature/s02-authenticated-sessions. أول شريحة AUTH8a مخطط جلسات D-038/D-133/D-134 واختبارات MariaDB/rollback ضمن المسارات المسجلة في CLAUDE_S02_AUTH8_REVIEW.md؛ يليها خدمة الجلسات وربط الدخول بمراجعة منفصلة. لا حساب حي أو نشر أو فتح bootstrap/SMTP ولا منح صلاحيات بمجرد إنشاء جدول.

2026-10-02: AUTH7 تنفيذها ومراجعتها مغلقان على e880cc9، PR #23 بانتظار فحوص الرأس التوثيقي ثم الدمج. Claude قبل إصلاح رسالة expiry والجلسة المحفوظة وGET بلا كتابة وإصلاح redirect singleton في الاختبار فقط؛ MariaDB فعلي 225/4181 قبل وبعد reset بلا skip. التالي بطاقة D-038 للجلسات/الدخول الفعلي والصلاحيات، لا بدء تلقائي أو تجاوز التفعيل. البنود التالية تاريخية.

AUTH7: تنفيذ Codex ومراجعة Claude على feature/s02-owner-onboarding-http من main c54a153 بعد دمج AUTH6b. نطاق المسارات والقبول محدد في CLAUDE_S02_AUTH7_REVIEW.md؛ ربط HTTP بالتفعيل المقيد فقط. لا فتح جلسة active أو اختصار سياسة الجهازين/الخمول/12 ساعة أو نشر/فتح bootstrap.

S-02-AUTH6b: مكتملة ومراجعة Claude وMariaDB CI، #22 مدموجة على main c54a153 من head 4915280؛ 198/3619 قبل وبعد full reset و33/371 بعد rollback TOTP بلا skip. نطاق الخدمة والاختبارات والمكتبة في CLAUDE_S02_AUTH6B_REVIEW.md. لا دخول active أو نشر أو فتح bootstrap؛ HTTP في AUTH7، ثم جلسات D-038 والتفعيل.

تنفيذ `S-01` على خطوات صغيرة: تأسيس Laravel أولاً، ثم الفحوص المحلية، ثم CI، ثم Staging والرجوع. وفق D-224 يمكن تطوير متطلبات الحجوزات الضرورية محلياً على فرع مستقل قبل إغلاق Staging، مع بقاء الاعتماديات والمراجعة واختبارات MariaDB وبوابة النشر إلزامية.

## المهام النشطة

الحالة الحالية AUTH7 أعلاه. بطاقات UI2/UI1/AUTH6a التالية تحفظ تاريخ التنفيذ؛ UI2 مدموجة #21 على dc7e4ad ومراجعة/final CI ناجحان، وليست بانتظار الدمج الآن. أي عبارة أقدم عن AUTH6b غير منفذة استُبدلت بإغلاقها أعلاه.

S-02-UI2: تنقل الموبايل بطلب المالك 2026-10-01، مكتملة ككود ومراجعة Claude على 141a0fc، تنتظر CI والدمج. Base d987bc2. المسارات: resources/views/owner/preview.blade.php وpublic/css/owner-preview.css وpublic/js/owner-navigation.js وlang/ar/en/owner_preview.php وtests/Feature/OwnerPreviewTest.php ومرجع CLAUDE_S02_UI2_REVIEW.md والحالة/التحقق/التغيير. القبول: هامبرغر واضح تحت الشريط، قائمة عمودية مغلقة افتراضياً، RTL/LTR، لمس 44px ولوحة مفاتيح وإغلاق Escape وإعادة التركيز، تفاصيل native دون اعتماد على JS لفتحها. لا إغلاق عند النقر خارجها كي لا يتحرك المحتوى تحت الإصبع. لا تغيير صلاحية أو بيانات أو نشر. بعدها AUTH6b ثم HTTP والجلسات ببطاقات منفصلة.

S-02-UI1: مكتملة كمعاينة محلية ومراجعة وCI؛ Claude قبل e8cfada دون مانع، head 2fae829 أخضر، #20 مدموجة main@8a7a5cc وفحوص main ناجحة. حذف remote feature/s02-owner-preview المدموج فقط. المالك Codex. المسارات الفعلية: routes/web.php، resources/views/owner/، lang/ar/en/owner_preview.php، public/css/owner-preview.css، tests/Feature/OwnerPreviewTest.php، مرجع CLAUDE_S02_UI1_REVIEW.md والحالة/المهام/التحقق/التغيير. RTL/LTR ومتجاوبة، الأقسام والمال المنفصل بالعملة وتنبيهات/تفاصيل بحالات فارغة صريحة، معاينات skeleton/failure/denied، لا أرقام تشغيلية أو بيانات شخصية وهمية، لا DB/Auth/POST/تصدير أو نشر. GET محلي/testing فقط وloopback IP/host مثل UI0؛ هذه ليست واجهة دخول مخولة. AUTH6b لم تبدأ كوداً وتستأنف لاحقاً دون فتح bootstrap.

S-02-AUTH6a: مخطط TOTP ورموز الاسترداد، مكتملة ومندمجة #19 على main@740b885 وفحوص main ناجحة. Claude أغلق O1/O3، MariaDB 174/3341 بلا skip و16/105 للـrollback المنعزل. لا خدمة OTP أو مكتبة أو HTTP أو حسابات حية أو نشر. AUTH6b التالية على feature/s02-totp-service من main@8a7a5cc، دون كود خدمة بعد. بقية وصف AUTH6 أدناه تاريخ تخطيط لا مهمة Claude جارية.

S-02-AUTH5: إرسال تحقق بريد أول Owner — مقبولة ككود ومراجعة وCI على 88b28d9؛ Claude أغلق الملاحظات وCodex تحقق من 158/3236 على MariaDB بلا تخطٍ، ولا تشغيل حي. Base a19522b، فرع feature/s02-email-delivery. النطاق المرشح app/Identity/FirstOwnerEmailDelivery.php وapp/Mail وapp/Console/Commands/عامل محدود وconfig/mail.php وresources/views/emails وlang/ar/en/email_verification.php وtests/Feature/FirstOwnerEmailDeliveryTest.php وmariadb-contract.yml ومرجع AUTH5/الحالة/المهام/التحقق/التغيير؛ لا تعديل مخطط إلا بعد خطة ومراجعة الحاجة. القبول: SMTP خارج معاملة، قفل وCAS وإعادة تحقق أهلية/تحدٍ وبريد، رمز عشوائي خام في الذاكرة فقط، 900 ثانية وفق D-227، نتيجة unknown لا يعاد إرسالها عميانياً، fail-closed عند log/array أو إعداد ناقص، MariaDB وتنافس/انقطاع ومراجعة Claude. لا SMTP حي أو HTTP أو تفعيل حساب أو فتح bootstrap أو نشر بهذه البطاقة.

S-02-AUTH6: TOTP أول Owner — قيد التخطيط لدى Claude بطلب المالك بعد دمج AUTH5؛ Codex ينفذ لاحقاً ويختبر. Base 9cebd14، فرع feature/s02-owner-totp. نطاق التخطيط: CLAUDE_S02_AUTH6_REVIEW.md والحالة/المهام؛ نطاق التنفيذ المرشح composer.json/lock، app/Identity/FirstOwnerTotp.php وFirstOwnerOnboarding.php، migrations user_totp_credentials/recovery_codes، lang/ar/en/totp.php، tests/Feature/FirstOwnerTotpTest.php وTotpSchemaTest.php، workflow MariaDB ونموذج الهوية والتحقق/التغيير والقرارات عند اعتماد سياسة. القبول: السر مشفر، عشرة رموز أحادية العرض مجزأة، proof محدود وبريد موثق، منع replay وتنافس واختبار rollback/MariaDB ومراجعة Claude. لا HTTP أو حساب active أو جلسة أقسام أو إعادة تهيئة/طوارئ أو نشر في هذه البطاقة. لا تثبيت مكتبة أو كود قبل اكتمال الخطة وحسم السياسات الجديدة.

تثبيت AUTH5 بعد التخطيط المصحح: D-228 معتمدة؛ Codex ينفذ العامل في FirstOwnerEmailDelivery منفصلاً عن request/consume مع helper awaitingVerification مشترك بلا تكرار. تضاف FirstOwnerEmailVerification للـhelper فقط وroutes/console.php لأمر مقفل بثابت false، وDECISIONS لتسجيل اعتماد المالك ضمن النطاق. الرابط المقترح /onboarding/email/verify#token=... اختبار عقد فقط، ولا إرسال حي قبل بطاقة HTTP تراجع الاستقبال وتفتح القفل صراحةً. لا scheduler أو migrations جديدة؛ SMTP timeout 30 ثانية وlease 300 حدان تقنيان، لا سياسة محاولات جديدة. claim المنقطع أو exception نقل نتيجته unknown، ولا retry تلقائي لهذا التحدي.

تصحيح نطاق تنفيذ AUTH5: الأمر الفعلي app/Console/Commands/DeliverFirstOwnerEmail.php لا routes/console.php، ويضاف EmailDeliveryCommandTest.php و.env.example لتوثيق MAIL_TIMEOUT. SMTP timeout مهلة socket read/write، لا سقف زمن الإرسال الكامل؛ انتهاء lease لا يسمح إعادة SMTP. مرجع Claude يسجل الملاحظات الاختيارية وبوابات التفعيل المؤجلة.

S-02-GIT1: مقبولة ومكتملة: كل الطلبات القديمة مدموجة إلى main على 9a3d0b2، Claude أغلق مراجعات التكامل وCI/MariaDB ناجحتان. حذفت 17 remote refs مثبتة الدمج دون local worktree أو تغييرات المستخدم أو نشر. المرجع BRANCH_INTEGRATION.md وسجل VERIFICATION؛ EMAIL/TOTP مهام منفصلة.

S-02-DB0: فرع فحص MariaDB الوسيط الموجود سابقاً، 99b5a48..54d2907 وPR #17. Codex أغلق فجوة تتبع المهمة، وClaude راجع workflow واختبار MariaDbContractTest بلا مانع ضمن GIT1؛ فحوص PR الحالية ناجحة. مرجع المراجعة BRANCH_INTEGRATION.md؛ لا تنفيذ أو DB حية جديدة.

بدأت `S-01` بعد موافقة صاحب المشروع الصريحة بتاريخ 2026-09-27. المالك الحالي Codex، والنطاق محصور في أساس Laravel وبيئة الاختبار وCI وStaging والرجوع؛ لا جداول مجال ولا Production ولا اتصال بالأنظمة الحالية.

| الرقم | العنوان | المرحلة | المالك الحالي | الحالة | مسارات التنفيذ | مستندات التخطيط والمراجعة | معايير القبول |
|---|---|---|---|---|---|---|---|
| S-02-AUTH4 | طلب واستهلاك تحقق بريد أول Owner | مقبولة للكود والمراجعة وCI فقط | Codex؛ Claude أغلق الملاحظات | 21b9370 وPR مسودة #16 فوق AUTH3؛ CI/MariaDB push/PR ناجحة؛ لا worker بهذه البطاقة | migrations 000007/000008، FirstOwnerEmailVerification وFirstOwnerOnboarding، lang/ar/en/email_verification.php، tests/Feature/FirstOwnerEmailVerificationTest.php، mariadb-contract.yml، القرارات/نموذج البيانات/01 و05 ومرجع AUTH4/الحالة/المهام/التحقق/التغيير | D-171 وD-176 وD-129 وD-226 وD-227 وD-027؛ AUTH3 | challenge/outbox ذريان بلا أسرار؛ قفل المستخدم ثم فحص proof والموعد قبل الكتابة؛ رابط واحد وتجديد stamp بنفس المهلة؛ MariaDB ومراجعة Claude؛ لا SMTP/mint أو HTTP أو حساب حي أو نشر |
| S-02-AUTH3 | جلسة إكمال تفعيل أول Owner المقيدة | مقبولة للكود والمراجعة وCI فقط | Codex؛ Claude راجع | 5d9edf1 وPR مسودة #15 فوق AUTH2؛ Claude أغلق الملاحظات، CI/MariaDB push/PR ناجحة | app/Identity/FirstOwnerOnboarding.php وFirstOwnerPassword.php وFirstOwnerCredentials.php لإعادة استخدام الاستعلام وtests/Feature/FirstOwnerOnboarding*Test.php وlang/ar وlang/en و.github/workflows/mariadb-contract.yml ومرجع البطاقة/الحالة/التحقق/التغيير | D-036 وD-064 وD-128 وD-176 وD-226؛ AUTH1 وAUTH2 | تحقق AUTH2 قبل الإصدار؛ جلسة Laravel خادمية 15 دقيقة مطلقة بلا Auth::login أو أسرار؛ تجديد الهوية وCSRF، إعادة فحص الحالة وhash/الدور/الحارس والقفل؛ انتهاء بلا فقد تقدم؛ ربط تغيير الكلمة دون تجاوز العداد أو تمديد المهلة؛ MariaDB ومراجعة Claude؛ لا HTTP أو حساب حي أو نشر |
| S-02-AUTH2 | التحقق من بيانات أول Owner وقفل المحاولات | مكتملة ككود ومراجعة وCI فقط | Codex؛ Claude أغلق I-1 | 53277d5 وPR مسودة #14؛ CI وMariaDB push/PR ناجحة؛ بلا دخول أو دمج/نشر | app/Identity/FirstOwnerCredentials.php وtests/Feature/FirstOwnerCredentialsTest.php وlang/ar وlang/en و.github/workflows/mariadb-contract.yml وملفات القرار/الحالة/التحقق/التغيير/مرجع البطاقة | D-035 وD-036 وD-064 وD-128 وD-176 وD-226؛ AUTH1 | تحقق كلمة مؤقتة أو دائمة ضمن pending لأول Owner؛ عداد وقفل ذريان على MariaDB؛ رفض الحالة غير المؤهلة والتنافس والأسرار؛ لا جلسة كاملة أو HTTP أو تفعيل أو فتح bootstrap أو نشر؛ جلسة 15 دقيقة محفوظة للبطاقة التالية |
| S-02-AUTH1 | استبدال كلمة أول Owner المؤقتة | مكتملة ككود ومراجعة وCI فقط | Codex؛ Claude راجع وأغلق I-1 | `b14c4bd` وPR مسودة #13؛ CI وMariaDB push/PR ناجحة؛ لا HTTP أو حساب حي أو دمج | app/Identity/FirstOwnerPassword.php وtests/Feature/FirstOwnerPasswordTest.php وlang/ar وlang/en و.github/workflows/mariadb-contract.yml ومرجع البطاقة والحالة والتحقق والتغيير | D-036 وD-064 وD-128 وD-176 وD-225، AUTH0 | تحقق الكلمة المؤقتة والصلاحية والحالة والقفل، سياسة AUTH0، استهلاك ذري تحت التنافس، بقاء pending حتى البريد/TOTP، MariaDB حقيقية ومراجعة Claude؛ لا جلسة أو فتح bootstrap أو نشر |
| S-02-AUTH0 | سياسة الكلمة الجديدة وتجزئة Unicode | مكتملة ككود ومراجعة وCI فقط | Codex؛ Claude اعتمد الكود والتحسين | `15af318` وPR مسودة #12؛ 26 ناجحة/56 تحققاً محلياً، CI وMariaDB push/PR ناجحة، وافق المالك D-225؛ لا دمج | config/hashing.php وapp/Identity وlang/ar وlang/en وtests/Feature وDECISIONS ومرجع البطاقة/الحالة/التحقق/التغيير | D-036 وD-064 وD-176 وD-225؛ CLAUDE_S02_AUTH0_REVIEW.md | حد أدنى 15 ودعم المسافات/العربي؛ تجزئة لا تقطع bytes؛ known breach fail-closed؛ اختبارات HTTP معزولة وتجزئة حقيقية؛ لا جلسة أو حساب حي أو فتح bootstrap |
| S-02-ID4 | تهيئة أول Owner مرة واحدة بأمر محمي | مكتملة ككود ومراجعة وCI فقط | Codex؛ Claude راجع وأغلق F1/F2 | `5836f2c` وPR مسودة #11؛ MariaDB وCI push/PR ناجحة، لا دمج | migration حارس التهيئة، `app/Identity/` و`app/Console/Commands/` واختبارات MariaDB وCI ومرجع البطاقة والحالة والتحقق/التغيير | D-036 وD-064 وD-169 وD-176 وD-180 وD-224 ومخطط الهوية | CLI طرفية موثوقة؛ قفل كودي حتى اكتمال أول الدخول/البريد/TOTP، قاعدة هدف صريحة، Owner واحد تحت التنافس، كلمة عشوائية مجزأة/24 ساعة، pending_first_login بلا قسم وبريد غير موثق، إغلاق دائم؛ لا حسابات حية أو تفعيل جلسة أو استضافة |
| S-02-ID3 | تهيئة عدادات الأكواد وحجز رمز دائم | مقبولة للكود والمراجعة وCI فقط | Codex | `d85ce30` على فرع مستقل وPR مسودة #9 فوق ID2؛ MariaDB وCI push/PR خضراء؛ أغلق Claude ملاحظتي التزامن والتراجع؛ بلا حساب أو دخول أو Staging أو دمج | migration تهيئة `account_code_sequences`، خدمة حجز ضمن `app/Identity/`، اختبارات MariaDB في `tests/Feature/`، `.github/workflows/mariadb-contract.yml` وملفات الحالة والتحقق/التغيير ومرجع Claude | D-169 وD-176 وD-224، مخطط الهوية، S-02-ID2 | صف لكل `CR`/`HR`/`OWN` من 1 بلا حجز، حجز ذري بقفل صف ومعاملة مستقلة ورمز دائم غير معاد، فشل لاحق لا يرجع العداد، فحص MariaDB وrollback ومراجعة Claude؛ لا حساب أو مصادقة أو واجهة في هذه البطاقة |
| S-02-UI0 | معاينة محلية لشاشة الدخول دون مصادقة | مقبولة محلياً ومراجعة | Codex | 4 اختبارات مخصصة ناجحة؛ PHPUnit الكامل وPint ناجحان محلياً، وأغلق Claude ملاحظتيه؛ لا دخول حقيقي ولا نشر أو دمج | `routes/web.php` و`resources/views/identity/` واختبار Feature وملفات الحالة/التحقق فقط | WF-01 وD-038 وموجز UX؛ مراجعة Claude مكتملة | صفحة عربية RTL وإنكليزية LTR متجاوبة، حقول واضحة وتنبيه معاينة، مسار GET محلي/اختبار فقط ويرفض hostname عام حتى لو ضُبط APP_ENV خطأ؛ لا POST أو جلسة أو حساب؛ لا Staging أو دمج |
| S-02-ID2 | جدول حجز رموز الحسابات الدائمة على MariaDB | مقبولة للكود والمراجعة وCI فقط | Codex | `5b55238` على فرع مستقل وPR مسودة #8 فوق ID1؛ MariaDB وCI push/PR خضراء بعد إعادة تشغيل فحص PR الملغى؛ أغلق Claude ملاحظة اختبار الفراغ؛ بلا حسابات أو دخول أو Staging أو دمج | `database/migrations/2026_09_30_000004_create_account_code_sequences_table.php` و`tests/Feature/AccountCodeSequencesSchemaTest.php` و`.github/workflows/mariadb-contract.yml` ومرجع البطاقة والحالة والتحقق/التغيير فقط | D-169 وD-176 وD-224، مخطط الهوية، S-02-ID1 | جدول `CR`/`HR`/`OWN` بقيمة تالية موجبة وقيد وفحص حقيقي على MariaDB، rollback/recreate، مراجعة Claude؛ لا إصدار رمز ولا إنشاء Owner أو دخول في هذه البطاقة |
| S-02-ID1 | مخطط حسابات المستخدمين على MariaDB دون تفعيل الدخول | مقبولة للكود والمراجعة وCI فقط | Codex | `302f6a4` على فرع مستقل وPR مسودة #6 فوق ID0؛ MariaDB وCI push/PR خضراء؛ أغلق Claude ملاحظاته الثلاث بعد الإصلاح؛ لا Staging أو حسابات حية أو دمج | `database/migrations/` لجدول `users`، `tests/Feature/UsersSchemaTest.php`، `.github/workflows/mariadb-contract.yml`، مرجع المراجعة والحالة ونموذج البيانات والتحقق/التغيير فقط | D-026 وD-035 وD-180 وD-183 وD-184 وD-224، مخطط الهوية، S-02-ID0 | أعمدة الحساب والـFK والـUNIQUE/CHECK والفهارس والتراجع وإعادة الإنشاء على MariaDB؛ تمييز ما يبقى لخدمة المجال؛ مراجعة Claude؛ لا إنشاء مستخدم فعلي أو صلاحيات أو دخول أو نشر |
| S-02-ID0 | جداول الأقسام والأدوار كأساس هوية محدود | مقبولة للكود والمراجعة وCI فقط | Codex | `d408fc3` على فرع مستقل وPR مسودة #5؛ MariaDB وCI push/PR خضراء؛ أغلق Claude ملاحظة DDL المهمة؛ لا نشر أو تعديل Staging | `database/migrations/` لجداول `departments` و`roles` فقط، `.github/workflows/mariadb-contract.yml`، `tests/Feature/IdentitySchemaTest.php`، `DECISIONS.md` لنقل D-224 المعتمد، ومرجع البطاقة/نموذج البيانات/الحالة/التحقق/التغيير | D-026 وD-224، مخطط الهوية، `DATABASE_STRATEGY.md` | إنشاء/rollback/إعادة إنشاء على MariaDB 10.11، InnoDB/utf8mb4، القيود والفهارس الأساسية والرفض، ثم مراجعة Claude؛ لا حسابات أو صلاحيات أو بيانات Staging بهذه الشريحة |
| S-01-D3f | استهلاك حزمة inbox إلى مرشح خاص دون تفعيل | كود ومراجعة وCI مكتملون | Codex مع مراجعة Claude | نجح Linux CI بلا تحذيرات على `a07aed0` ومراجعة Claude؛ لا تنفيذ حي | `tools/deploy/ConsumedInbox.php` و`tests/Feature/ConsumedInboxTest.php` و`docs/00-context/S01_D3F_REVIEW.md` وملفات الحالة والتحقق/التغيير وCI عند الحاجة | D3d وD3e ومانيفست الحزمة المعتمد | قفل الرفع نفسه، فحص البصمة والملكية والـZIP، زوج مرشح/أرشيف خاص، رفض الأيتام والمخلفات، CI Linux ومراجعة Claude؛ لا public أو DB أو تفعيل |
| S-01-D3e | تحقق وبناء نسخة خاصة من الحزمة الواردة، بلا تفعيل | مراجعة واختبار CI مكتملان؛ لا تشغيل حي | Codex | اجتاز Linux CI في `4e61fb3`؛ لم يُثبّت على الخادم | `tools/deploy/ReceivedBundlePreflight.php` و`tests/Feature/ReceivedBundlePreflightTest.php` ومرجع D3e وسجلات الحالة | D3 plan وD3a وD3d وD-223 | مصدر ثابت في inbox، 0600/0700/مالك ونوع صحيح؛ نسخة خاصة محدودة ببصمة SHA قبل فتح ZIP؛ رفض الخاطئ بلا تفعيل أو تغيير public/DB؛ اختبار Linux والمحلي؛ خطوة استهلاك/تنظيف inbox منفصلة ومراجعة قبل النقل الحي التالي |
| S-01 | أساس Laravel وCI وStaging | تنفيذ واختبار وتوثيق | Codex | نشطة — الأساس وCI مدموجان؛ إصلاح ملاحظات مراجعة Claude جارٍ قبل Staging والرجوع | ملفات أساس Laravel في جذر المستودع، `.github/workflows/`، و`docs/03-delivery/` وملفات الحالة؛ يمنع لمس الأنظمة القديمة أو Production | `docs/01-planning/S01_ACCEPTANCE_CRITERIA.md` وD-013 وD-065 وD-109 | لا تغلق إلا بعد نجاح الفحوص والعزل وStaging وفشل النشر والرجوع وفق معيار S-01 |
| S-01-R1 | مراجعة Claude للأساس المدموج من S-01 | مراجعة قراءة فقط ثم تسوية | Codex | ملاحظاتها عولجت في PR رقم 2 ونجح CI؛ تنتظر إعادة مراجعة B1 وB2 وI1 قبل الدمج | لا كتابة من Claude؛ إصلاح Codex محصور في أساس S-01 وCI والتوثيق | `docs/00-context/S01_CLAUDE_REVIEW.md` و`docs/01-planning/S01_ACCEPTANCE_CRITERIA.md` | إغلاق B1 وB2 وI1 إلى I5، نجاح CI، ثم إعادة مراجعة مستهدفة قبل Staging |
| T-001 | مراجعة خطة Caesar CRM كاملة وتصحيحها وتطويرها | تخطيط وتعديل وثائق | صاحب المشروع مع Codex | نشطة لاستكمال بقية البوابة بعد اعتماد D-052 إلى D-068 | ملفات القرارات والحالة المرتبطة بمراجعة T-001 فقط؛ يمنع التعديل على ملفات T-002 | تسليم Claude ومراجعة Codex المستقلة وقرارات صاحب المشروع و`CORE_WORKFLOW_PARITY_BASELINE.md` | استكمال الحقول التفصيلية والصلاحيات وواجهات القبول وبقية بوابة ما قبل التنفيذ قبل قبول T-001 |
| T-002 | تقييم إعادة استخدام CRM والمكتبات المفتوحة المصدر | بحث وتخطيط فقط | صاحب المشروع | مقبولة الاتجاه بقرار D-066 | `docs/01-planning/OPEN_SOURCE_REUSE_REVIEW.md` وملف المصفوفة الجديد و`docs/00-context/CLAUDE_T002_HANDOFF.md` وصف T-002 فقط في هذه اللوحة | `docs/00-context/CLAUDE_T002_PROMPT.md` والملفات المرجعية المذكورة داخله ومصادر المرشحين الرسمية | اعتُمد Laravel مخصص مع حزم MIT منتقاة وعدم اتخاذ CRM كامل أساساً؛ لا تثبيت قبل فتح البوابة |
| T-003 | مراجعة الأسئلة الوظيفية المفتوحة وONLYOFFICE على VPS خارجي | بحث ومراجعة تخطيطية قراءة فقط | صاحب المشروع مع Codex | مكتملة ومراجعة؛ القرارات D-052 إلى D-066 معتمدة | لا مسارات كتابة للأنظمة القديمة | `docs/00-context/CLAUDE_T003_PROMPT.md` وقرارات D-052 إلى D-066 | روجعت التوصيات بنداً بنداً؛ صحح المالك أن ONLYOFFICE منشور على Hostinger VPS ويعمل، ولم يُكتب كود أو يُنفذ نشر |
| T-004 | تصميم المحادثة الداخلية | تخطيط ومراجعة قراءة فقط | صاحب المشروع مع Codex | مكتملة ومراجعة ومعتمدة في D-068 | لا مسارات كتابة للأنظمة القديمة | `docs/00-context/CLAUDE_T004_PROMPT.md` و`CLAUDE_T004_HANDOFF.md` وD-067 وD-068 | اعتُمد النقل والخصوصية والصلاحيات والمرفقات والأرشفة؛ بقي تحويلها إلى تصميم تنفيذي واختبارات ضمن T-001 |
| T-005 | مراجعة UX وكل التخطيط بعد T-004 | مراجعة وتسوية ملاحظات | صاحب المشروع مع Codex | مكتملة ومراجعة؛ القرارات D-109 إلى D-114 معتمدة | لا توجد مسارات كتابة لـClaude | `docs/00-context/CLAUDE_T005_PROMPT.md` و`CLAUDE_T005_HANDOFF.md` وملفات UX | اعتُمدت طبقة الواجهة وسُويت الإجازات والبحث والتخصيص والتسمية، وأضيف WF-11 وWF-12 وصُححت ملاحظات Wireframes المباشرة |
| T-006 | مراجعة نموذج بيانات الفيزا مقابل النظام السابق ومشكلاته | مراجعة تخطيطية قراءة فقط | صاحب المشروع مع Codex | مكتملة ومسوّاة؛ أُغلقت الملاحظات حتى D-168 | لا توجد مسارات كتابة؛ `D:\visa` و`D:\caesar-crm` قراءة فقط | `docs/00-context/CLAUDE_T006_PROMPT.md` و`CLAUDE_T006_HANDOFF.md`، وD-139 إلى D-168 | سُلّمت مراجعة Claude وتحقق Codex من الأدلة وعدم الكتابة، واعتمد المالك القرارات التصحيحية حتى D-168؛ انتقلت النتائج إلى T-007 |
| T-007 | تصميم نموذج البيانات التنفيذي والقيود والفهارس | تخطيط تقني وتوثيق فقط | Codex | مكتملة داخلياً من جهة التصميم — ملكية الجداول والتكامل وقواميس الوحدات مغلقة، وI-01 إلى I-06 موزعة كإثباتات تشغيل إلزامية على أول بطاقات التنفيذ التي تستخدمها. لا migrations ولا قاعدة فعلية قبل البوابة والإذن الصريح | `docs/02-architecture/DATA_MODEL.md` و`docs/02-architecture/data-model/` وملفات الحالة وروابط الفهرس فقط | القرارات والمواصفات المعتمدة و`06-integration-review.md`؛ مراجعة Claude لاحقة لكل بطاقة وفق D-220 | لكل وحدة رسم علاقات وقاموس جداول وقيود وفهارس ومعاملات واختبارات قبول؛ إثبات MariaDB والتزامن والأداء يتم داخل البطاقة المعنية ولا يُدعى مسبقاً |
| T-008 | تهيئة GitHub Private لنسخة التخطيط | تجهيز Git فقط بلا نشر تطبيق | Codex | مكتملة — تدقيق الملفات وإضافة `.gitignore` ورفع `main` إلى المستودع الخاص | `.gitignore` وملفات حالة المشروع وعمليات Git المحلية وRemote `alideeb1122/caesar-crm` | D-065 وD-178؛ لا Laravel ولا Staging/Production في هذه المهمة | لم تظهر أسرار أو بيانات تشغيلية في الفحص؛ Commit وPush ناجحان، مع بقاء بوابة البرمجة مغلقة |
| T-009 | تقسيم التنفيذ المستقبلي إلى شرائح صغيرة قابلة للتحقق | تخطيط فقط | Codex | مبدأ الشرائح والديمو معتمدان في D-193؛ عدّل D-219 المراجعة لكل بطاقة، وعدّل D-220 M-01 إلى ديمو أولي ذي معنى مستهدف في 2026-10-01 مع ملف مرجع Claude إلزامي لكل بطاقة؛ لا إذن تنفيذ حتى إغلاق البوابة صراحةً | `docs/01-planning/INCREMENTAL_DELIVERY_TASKS.md` و`docs/00-context/CLAUDE_TASK_REVIEW_TEMPLATE.md` وروابطهما وملفات الحالة | `ROADMAP.md` وبوابة ما قبل التنفيذ وقرارات النطاق؛ لا تداخل مع T-007 | مراجعة واختبار داخلي لكل بطاقة، ومرجع يربط قراراتها بالكود والاختبارات والـcommit؛ M-01 ليس Production ولا يلغي S-15/S-16 |

### نتيجة T-001

اكتمل عمل Claude في 2026-09-10 وسُلّم في `docs/00-context/CLAUDE_T001_HANDOFF.md`.

- لم يُكتب أي كود تطبيقي، ولم تُنشأ قاعدة بيانات، ولم يُثبت Laravel، ولم يُعدل أي من الأنظمة الثلاثة، ولم يُنفذ Commit أو Push.
- الملفات المنشأة: `docs/01-planning/LEGACY_EVIDENCE_T001.md`، و`docs/01-planning/PLANNING_BACKLOG_T001.md`، و`docs/02-architecture/adr/0005-record-ownership-and-visibility.md`، و`docs/02-architecture/adr/0006-money-and-currency-model.md`. اعتُمد ADR-0005 لاحقاً بقرار D-033 وADR-0006 بقرار D-034.
- الملفات المعدلة: `REQUIREMENTS.md`، و`ROLES_PERMISSIONS.md`، و`PRE_IMPLEMENTATION_GATE.md`، و`CROSS_CUTTING_DISCUSSIONS.md`، و`EXISTING_WORKFLOW_DISCOVERY.md`، و`HOSTING_DISCOVERY.md`، و`ROADMAP.md`، و`BACKLOG.md`، و`ARCHITECTURE.md`، و`DATA_MODEL.md`، و`adr/README.md`.
- لم يُعدَّل `DECISIONS.md` ولا `PROJECT_STATE.md` ولا `CHANGELOG.md`. ستة مقترحات تعديل على قرارات معتمدة مسجلة في القسم الثامن من التسليم بانتظار قرار صاحب المشروع.
- المطلوب من Codex: مراجعة الملفات والملاحظات مع صاحب المشروع بنداً بنداً، ثم تحديث ملفات القرارات والحالة والسجل بما يُعتمد فقط.
- اكتملت مراجعة Codex المستقلة. اعتمد صاحب المشروع D-033 للملكية ومنع النقل، وD-034 لعرض كل عملة على حدة بلا تحويل.
- كان تسليم T-001 يقترح استخدام الرقم `T-002` لقرارات الأساس؛ بعد إغلاق الملكية والعملات وملاحظة صاحب المشروع حول إعادة الاستخدام، اعتُمدت T-002 الحالية لتقييم المصادر المفتوحة، وتعود المصادقة وبنية الدور والقسم إلى مسار مراجعة T-001 بعدها.

محادثة التنسيق المثبتة للمهمة `T-001`: `01a08868-07f3-7382-8031-7ed7dce5ad4a` بعنوان `مراجعة خطة Caesar CRM مع Claude`.

### نتيجة T-002

اكتمل عمل Claude في 2026-09-11 وسُلّم في `docs/00-context/CLAUDE_T002_HANDOFF.md`. اكتملت مراجعة Codex المستقلة واعتمد صاحب المشروع اتجاهه في D-066.

- لم يُكتب أي كود، ولم يُنفَّذ Composer، ولم تُثبَّت أي حزمة، ولم يُستنسخ أي مستودع، ولم تُنشأ قاعدة بيانات، ولم يُنفَّذ Commit أو Push، ولم يُلمس `D:\visa` أو `D:\RES` أو `D:\دوام`.
- الملفات المنشأة: `docs/01-planning/OPEN_SOURCE_CANDIDATE_MATRIX_T002.md` و`docs/00-context/CLAUDE_T002_HANDOFF.md`.
- الملف المعدَّل: `docs/01-planning/OPEN_SOURCE_REUSE_REVIEW.md` — أُضيف قسم «نتائج جولة الفحص T-002» مع بقاء المحتوى السابق كما هو.
- التوصية المقترحة: بناء Caesar CRM على Laravel 13 كـModular Monolith مخصص مع حزم MIT منتقاة، وعدم تبنّي أي CRM كامل أساساً للتطبيق. `krayin/laravel-crm` و`aureuserp/aureuserp` يبقيان مرجعين قرائيين.
- سبب رفض Krayin: يشترط رسمياً MariaDB `11.4 LTS+` والخادم `10.11.18` وفق D-026، ويوصي بـ3GB مقابل سقف 2GB، ويعارض D-021 وD-033 وD-034، ولا يغطي أياً من وحدات النسخة الأولى.
- لم يعدّل تسليم Claude أي قرار معتمد وقتها؛ وبعد المناقشة اعتُمد الاتجاه فقط في D-066، مع بقاء اختيار الحزم والإصدار رهناً بفحوص الاستضافة والبوابة.
- أكمل Codex التحقق المستقل من الحقائق الحاسمة ووافق على اتجاه التوصية، مع إبقاء Filament مشروطاً بتجربة لوحة الإدارة فقط وعدم استخدام MediaLibrary في النسخة الأولى.

## التسليم والملاحظات

برومبت T-002 محفوظ في `docs/00-context/CLAUDE_T002_PROMPT.md` وتسليمها في `CLAUDE_T002_HANDOFF.md`. اعتُمد اتجاه الأساس في D-066، ولا يبدأ تثبيت أو تنفيذ قبل إغلاق البوابة.

نقطة الاستئناف المشتركة: `docs/00-context/CURRENT_HANDOFF.md`.

## المهام المقبولة

- T-002 مقبولة الاتجاه بقرار D-066؛ اختيار الإصدار والحزم التفصيلية مؤجل إلى ما بعد فحوص الاستضافة.
- T-003 مكتملة ومراجعة، وقراراتها D-052 إلى D-066 معتمدة.
- T-004 مكتملة ومراجعة، وتصميم المحادثة معتمد في D-068.

## قواعد استخدام اللوحة

- يضاف صف قبل بدء أي عمل مفوض.
- ينتقل المالك حسب المرحلة: Claude للتخطيط والمراجعة، وCodex للتنفيذ والاختبار والتوثيق غالباً.
- يجوز أن يكون Claude مالك تنفيذ تعديل صغير ومحدد، ثم تكون مراجعته النهائية لدى Codex.
- لكل مهمة مالك حالي واحد فقط في اللحظة نفسها.
- يجب أن تكون المسارات المسموحة دقيقة، ولا يجوز تداخلها مع مهمة نشطة أخرى.
- عند الحاجة إلى ملف خارج النطاق، تتوقف تلك الجزئية حتى يُحدّث نطاق المهمة.
- لا تُنقل المهمة إلى `مقبولة` إلا بعد إغلاق الملاحظات المهمة والتحقق المناسب.
- تُحفظ نتيجة التسليم أو سبب التوقف بشكل مختصر وقابل للمتابعة.
- يسجل Codex رده على ملاحظات Claude بالدليل، ويُرفع الخلاف الجوهري المتبقي إلى المستخدم.
