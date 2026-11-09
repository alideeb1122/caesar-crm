# مراجعة S14-VISA المرحلة A — للمراجع المستقل Codex

## 1. هوية البطاقة

- رقم البطاقة: S14-VISA، المرحلة A فقط.
- العنوان: دورة التحديث دون اعتماد أولي مع حفظ الإرث.
- الهدف: إنشاء ← تحديث الموظف ← قرار الرئيس ← المالية؛ قفل بعد التعديل المعتمد؛ الاعتماد الأولي التاريخي يبقى مقروءاً وقابلاً لإعادة الأمر المكتمل؛ أمر الاعتماد الأولي الجديد مرفوض.
- الحالة: مصدر محلي غير مثبت، بلا commit. اختبارات DB لم تُنفذ محلياً.
- المالك الحالي: Claude منفذ بتكليف المالك؛ Codex مراجع مستقل. ملفات الإنتاج مجمدة أثناء قراءة Codex.
- خارج النطاق: B تفاصيل الكاش والترحيل072 (لم تبدأ)، C إعادة تصميم الواجهة والتقارير (لم تبدأ)، الحجوزات، التقويم، الدوام، tools/ops، النشر.

## 2. مصدر القرار والمواصفة

| المرجع | البنود | الصلة |
|---|---|---|
| `DECISIONS.md` أعلى الملف «استكمال الفيزا وحالات الكاش» | البند1 إلغاء شرط الاعتماد الأولي، البند2 أسماء الحالات القديمة | الدورة والقفل والتسميات |
| `S13_VISA_FLOW_COMPARISON.md` | الفروقات 1–3 | دليل الفرق عن D:\visa |
| `S14_VISA_IMPLEMENTATION.md` | الخطة A ونقطة التحقق A | النطاق والمخاطر |

## 3. نقطة Git الثابتة

- الفرع: `feature/s13-calendar-roster-notices`، Base `5dd8214`، لا review commit. النطاق: `git diff 5dd8214` للملفات أدناه. تغييرا التوثيق السابقان (DECISIONS/PROJECT_STATE وS13_VISA_FLOW_COMPARISON) من Codex قبل التكليف.

## 4. التغييرات

إنتاج (مجمد، كُتب في الجولة السابقة):
- `app/Visa/VisaChangeEligibility.php`: `open()` = نسخة حالية غير مقفلة ولا نسخة مقفلة قبلها، أو قفل D-255 تاريخي مثبت بإشعار request عند `locked_at`. `initiallyLocked` صار private.
- `app/Visa/VisaChangeRequests.php`: يستبدل رفض `initial_approval_required` بـ`open()`؛ الإعادة قبل الفحص كما كانت.
- `app/Visa/VisaInitialApproval.php`: يبقى فحص الجلسة/الدور/القسم/المفتاح/الحمولة؛ أمر مكتمل يُعاد كنتيجته الأصلية، اختلاف الحمولة يرفض، وأي أمر جديد يرفض `review` بـ`visa_initial_approval.retired` بلا كتابة. حُذف مسار الكتابة.
- `app/Finance/FinanceNotifications.php`: `request()` بلا مستدعٍ حي (يبقى تعريف الشكل التاريخي ويستعمله التجهيز الإرثي). `payload()` لا يعد حقلاً غائباً في نسخة قديمة تغييراً إلا إن جاءت له قيمة (تمهيد B؛ لا أثر على الحقول الحالية لأن كل اللقطات الحالية تحملها).
- `app/Visa/VisaChangeReviews.php` يستعمل `open()`؛ `app/Visa/VisaRequestSearch.php`: approved = أي إشعار مالية، notice_status = أحدث إشعار، ملخص الرئيس = أحدث إشعار لكل طلب؛ `app/Visa/HeadVisaReviews.php` تعليقات.
- `app/Http/Controllers/VisaReviewController.php` و`resources/views/visa/reviews/show.blade.php`: لا زر اعتماد أولي، نص `flow_help`؛ مسار approve يبقى للإعادة فقط.
- `routes/console.php`: `visa:legacy-open-changes` يبلغ فقط التعديلات المفتوحة التي لا يستطيع `open()` حسمها؛ سطر العد بقي حرفياً للمتحقق القائم.
- lang ar/en: أسماء الحالات القديمة (إعادة طلب…)، مراحل new/approved، `retired`، حذف `initial_approval_required` ومفاتيح الاعتماد غير المستعملة، وتصحيح تلميحات «الإتاحة اليدوية» إلى سياسة S13-V1 التلقائية (finance_mail/visa_change/visa_change_ui/visa_request_ui/visa_review_ui/visa_workspace/visa_admin).

اختبارات (هذه الجولة):
- جديد `tests/Support/LegacyVisaInitialApproval.php`: يكتب صفوف الاعتماد التاريخي نفسها (ledger بالتجزئة القانونية نفسها، قفل، `FinanceNotifications::request`، تدقيق) ويرفض ما كان الأمر يرفضه. لا يغير صلاحية أو تحققاً في التطبيق.
- `VisaInitialApprovalTest` أعيدت كتابته: صفوف تاريخية + إعادة + تعارض + رفض جديد؛ تصحيح إدخال ثم أول تحديث مباشر؛ القفل التاريخي يفتح تعديلاً واحداً ثم يقفل؛ رفض كل أمر جديد مع فحوص الإدخال والنطاق؛ إشعار request تاريخي fail/retry/unknown؛ HTTP بلا زر، إعادة إرسال نموذج قديم تعيد النتيجة وإرسال جديد 422.
- `VisaChangeRequestsTest`: جديد «طلب جديد يقدم أول تحديث ويعتمد ويرسل للمالية ويقفل»، «رفض أول تحديث وتصحيحه واعتماده مرة واحدة»، «فقط نسخة لم تقفل أو القفل التاريخي يفتح تعديلاً»؛ التجهيز `ready()` يستعمل الإرث.
- `VisaChangeProposalHttpTest`: الطلب الجديد يفتح النموذج ويقبل الإرسال (303) دون قفل؛ عداد المقترحات 2.
- `VisaBasicFilesTest`: حُذف سطر «لا تعديل قبل الاعتماد»؛ فحص `visa:legacy-open-changes` يمر للتعديل على نسخة غير مقفلة ويفشل للقفل بلا إشعار.
- `VisaWorkspaceHttpTest`: ملخص الإشعارات pending=1/superseded=0 (أحدث إشعار).
- استبدال التجهيز فقط في FinanceAlerts/FinanceDelivery/FinanceManualRetry/VisaAdministrativeCorrection/VisaChangeReviewHttp مع تحديث التعليقات.

لا ترحيل، لا تعديل بيانات أو لقطات تاريخية. الرجوع: إعادة الملفات؛ لا أثر بيانات.

## 5. التحقق المنفذ

| الفحص | الأمر | النتيجة |
|---|---|---|
| Feature A | `phpunit --filter='VisaChangeRequestsTest|VisaChangeProposalHttpTest|VisaChangeReviewHttpTest|VisaBasicFilesTest|VisaAdministrativeCorrectionTest|VisaWorkspaceHttpTest|FinanceAlertsTest|FinanceDeliveryTest|FinanceManualRetryTest|VisaInitialApprovalTest'` | 134 اختباراً، 0 نُفذ، 134 تخطٍ (لا MariaDB محلية). ليس نجاحاً. |
| Unit | `--filter=VisaReviewViewsTest` | 13: 11 نجح، 2 فشل (ar/en) — انظر F1 |
| صياغة | `php -l` لكل ملفات الاختبار المعدلة | بلا أخطاء |
| `git diff --check` | | نظيف |
| لم يُشغل | الحزمة الكاملة، Pint، JS، CI | بأمر المستخدم |

## 6. المخاطر وما لم يُختبر

- F1 (مانع لـCI العام): `tests/Unit/VisaReviewViewsTest.php:77` `test_ready_request_without_round_offers_initial_approval_and_return...` ما زال يتوقع زر الاعتماد الأولي، فيفشل لأن العرض حذفه عمداً. خارج المسارات المسموحة لي هذه الجولة؛ يلزم تعديل التوقع إلى عدم وجود `/approve` ووجود `visa_review_ui.flow_help` (و`keys['approve']` في التجهيز يمكن إبقاؤه).
- F2 (سؤال تصميم): ملخص الرئيس بـ«أحدث إشعار لكل طلب» يجعل فئة superseded صفراً دائماً (الأحدث لا يكون مستبدلاً). البديل عدّ كل إشعارات الفيزا حسب الحالة. يحتاج قراراً؛ الاختبار مضبوط على السلوك الحالي.
- F3: `visa:legacy-open-changes` غيّر معنى الفشل وأبقى نص سطر العد حرفياً لأن متحقق التفعيل في tools/ops لم يُقرأ (ممنوع). قد يكون النص مضللاً للمشغل؛ تحقق Codex/المستخدم من اعتماد المتحقق على رمز الخروج فقط.
- F4: `FinanceNotifications::request()` بلا مستدعٍ إنتاجي؛ أُبقي ليبقى تعريف الشكل التاريخي واحداً. بديله نسخ الشكل داخل التجهيز.
- F5: إعادة إرسال نموذج اعتماد أولي قديم بعد النشر تعطي 303 فقط إن كان الأمر مكتملاً؛ أمر `processing` عالق (غير ممكن بالمعاملة) يعطي RuntimeException كما قبل.
- لم يُتحقق: أي اختبار DB، الواجهة الحية، البريد، الصلاحيات الحية.

## 6-أ. جولة A3 — إصلاح ملاحظات Codex (2026-11-09)

ملف ملاحظات Codex الخارجي لم يُقرأ (رفض صلاحية القراءة)؛ نُفذت البنود الأربعة كما نقلها المستخدم.

| البند | الإصلاح | الدليل |
|---|---|---|
| P1 تجميع الملخص يتعارض مع `r.status` | `headSummary` يبني جدولاً مشتقاً بصف واحد لكل طلب `delivery_status` = أحدث إشعار، ثم يجمع خارجه بـ`latest.delivery_status`؛ لا يدخل `r.status`. الإشعارات السابقة تبقى في متابعة المالية ولا يُعد المستبدل مسلّماً. | `app/Visa/VisaRequestSearch.php`؛ اختبار جديد `VisaWorkspaceHttpTest::test_head_notice_summary_counts_each_request_once_by_its_latest_delivery_state_not_its_business_status`: حالتان تجاريتان مختلفتان بإرسال واحد (issued/cancelled → delivered=2)، حالة واحدة submitted بإرسالين مختلفين (failed_attention/queued)، وطلب بإشعار سابق delivered وأحدث retry_wait يُعد مرة واحدة في pending؛ المتوقع delivered2/pending2/attention1/superseded0 وapproved=5، والطلب الآخر وقسم آخر خارج العد، والقراءة لا تكتب مالية. الاعتمادات عبر `VisaChangeRequests` الحقيقي والتجهيز الإرثي؛ حالات الإرسال فقط تُضبط على الصفوف كبديل العامل. |
| F1 توقع زر الاعتماد | `VisaReviewViewsTest` أعيدت تسميته `test_ready_request_without_round_explains_the_update_flow_and_offers_only_return_not_initial_approval_or_decisions`: لا `/approve` ولا مفتاح e، وجود `flow_help`، CSRF داخل نموذج الإرجاع، ويبقى expected_version ومفتاح الإرجاع والملفات وXSS وقيود الروابط. تغيير عقد مقصود. | Unit 13/13 |
| صياغة «أُرسل للمالية» | `visa_change_ui.locked` ar/en: إشعار في قائمة الانتظار، والتسليم يُتابع منفصلاً، والاعتماد ليس تسليم بريد. | lang |
| إزالة فرق B الاستباقي | أعيد شرط `payload()` كما في الأساس؛ بقي تعليق `request()` فقط. | `git diff app/Finance/FinanceNotifications.php` |

إغلاق F2–F5: F2 مقصود—ملخص الطلبات يعرض أحدث إشعار لكل طلب، وتبقى فئة superseded معروضة (عادةً صفر لأن الأحدث لا يكون مستبدلاً) ولا تُعد مسلّمة؛ لا إعادة تصميم للعد. F3 عقد متحقق التفعيل في tools/ops غير متحقق ويبقى كذلك (ممنوع القراءة). F4 منتج request التاريخي استثناء توافق مراجَع للتجهيز الإرثي، لا سبب لإعادة هيكلة. F5 خطأ إعادة الأمر العالق processing لم يتغير، والمعاملة الذرية تمنع الالتزام النصفي.

ملاحظات جديدة خارج المسارات المسموحة (لم تُعدل):
- F6 صياغة «مُرسل/يُرسل للمالية» باقية في ملفات مجمدة: `visa_workspace` (approved stage_options/stages ar/en)، `visa_review_ui.flow_help` ar، `visa_initial_approval.retired` ar. تحتاج الصياغة نفسها «وُضع إشعار مالية».
- F7 Pint `--test` يفشل `ordered_imports` في اختبارات A من الجولة السابقة (FinanceAlerts/FinanceDelivery/FinanceManualRetry/VisaAdministrativeCorrection/VisaBasicFiles/VisaChangeProposalHttp/VisaChangeReviewHttp/VisaChangeRequests) بسبب موضع استيراد `LegacyVisaInitialApproval`؛ fixers أخرى (unary_operator_spaces…) تظهر في بعضها وغالباً سابقة للأساس—غير متحقق. أُصلح الترتيب في VisaWorkspaceHttpTest فقط.

نتائج A3: `php -l` للملفات الستة نظيف؛ `pint --test` للملفات الستة ناجح؛ `phpunit --filter='VisaReviewViewsTest|VisaWorkspaceHttpTest'`: 20، نجح 13 (Unit)، تخطى 7 (DB). التخطي ليس نجاحاً؛ سيناريوهات الملخص لم تُنفذ محلياً. `git diff --check` نظيف.

## 6-ب. جولة A4 (2026-11-09)

- P1 تجهيز ملخص الرئيس كان مخالفاً للمخطط: `$deliver` كان يغير `status` وحده، بينما 000036 يفرض delivered ⇔ `delivered_at`، وretry_wait بموعد `next_attempt_at`، وdelivered/superseded بلا موعد، والأوقات ≥ created_at. صار يكتب لكل حالة الحقول المطابقة بـ`UTC_TIMESTAMP(6)` (retry_wait بعد دقيقتين، failed_attention بلا موعد ولا تسليم). تجهيز قراءة فقط: لا SMTP ولا عامل، والمستلمون/الحمولة/الملفات كما جُمدت لأن الملخص يقرأ حالة الإشعار وحدها؛ لا ادعاء تنفيذ إرسال. حالة السابق-delivered/الأحدث-retry_wait هنا، وحالة السابق-superseded/الأحدث-queued في الاختبار القائم؛ بقيتا كلتاهما. لم يُعطل أي قيد ولم يُعدل ترحيل. لم يُنفذ على MariaDB.
- F6 محلولة: `visa_workspace` (approved ar/en)، `visa_review_ui.flow_help` ar/en، `visa_initial_approval.retired` ar/en تقول الآن إن الاعتماد يضع إشعار المالية في قائمة الانتظار/إشعار مسجّل، والتسليم يُتابع منفصلاً. لا تغيير قاعدة. بقي تعليق `STAGES` في VisaRequestSearch («version sent to finance») تعليق كود مجمد، لا نص واجهة.
- F7 محلولة: Pint (مُصلح) على الملفات الاثني عشر المسماة فقط، ثم `--test` ناجح. أعاد ترتيب الاستيراد وأسلوب الأساس؛ الفرق الصافي عن 5dd8214 في ملفات المالية هو التجهيز والاستيراد فقط.
- النتائج: Unit `VisaReviewViewsTest` 13/13؛ `VisaWorkspaceHttpTest` 7 تخطٍ (DB) ليس نجاحاً؛ `php -l` نظيف للملفات المسماة واللغات الست؛ `pint --test` ناجح لها؛ `git diff --check` نظيف.

## 7. المطلوب من المراجع

راجع A فقط: صحة `open()` وعدم إعادة فتح نسخ اعتمدت، عدم تغيير معنى إعادة الأمر التاريخي، كون التجهيز الإرثي مطابقاً لما كتبه الأمر القديم وليس باباً خلفياً، وتوقعات الاختبارات المغيرة أعلاه. شغّل الاختبارات على MariaDB/CI؛ التخطي ليس قبولاً. صنّف F1–F5.

## 8. رد Codex بعد المراجعة

| الملاحظة | القرار | الإصلاح أو الدليل | إعادة التحقق |
|---|---|---|---|
| تجميع status المتعارض مع r.status | مقبولة وأصلحت | استعلام مشتق delivery_status وتجميع خارجي مؤهل | راجع Codex الفرق؛ سيناريوDB حقيقي مضاف، لم ينفذ محلياً |
| توقع زر الاعتماد الأولي | مقبولة وأصلحت | غياب /approve ومفتاحه مع بقاء CSRF والإرجاع والحقول وXSS | Codex أعاد فحوص Visa/Finance Unit كاملة:219نجاحاً،1586تأكيداً |
| تجهيز delivered يخالف migration036 | مقبولة وأصلحت | delivered_at وnext_attempt_at متسقان مع الحالة، دون تعطيل قيد | Codex قرأ التجهيز وقارن قيود036؛ DBمتخطية محلياً |
| الفرق الاستباقي الخاص بـB في payload | مقبولة وأزيل | FinanceNotifications لم يعد يختلف تشغيلياً عن الأساس، تعليق إرثي فقط | مقارنة diff مباشرة |
| نصوص sent وتنسيق الاستيراد | مقبولة وأصلحت | AR/EN تصف انتظار الإرسال، Pint لمسارات الاختبار المحددة | Pint --test --dirty وdiff-check ناجحان مستقلاً |
| F2 وF4 وF5 | استثناءات توافق مبررة ضمنA | أحدث إشعار لكل طلب، منتج request للإرث، والخطأ غير الممكن لمعالجة نصف مكتملة لم يتغير | لا توسيع صلاحية أو إرسال جديد |
| F3 متحقق النشر | غير متحقق وباقٍ للنشر | tools/ops خارج القراءة؛ لم يفحص العقد الخارجي | لا إذن نشر من هذه المراجعة |

Codex لم يثبت قبول MariaDB أو بريد/حساب حي أو اكتمال قسم الفيزا. الفحص الموسع انتهى بلا إخفاق:1224نجاحاً/8163تأكيداً و2518تخطيDB، وZIP المنفصل1/7 ناجح؛ النتيجة في VERIFICATION. A فقط مرشحة لـCI، وB/C لم تبدآ.
