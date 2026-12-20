# سجل التغييرات

### ARGO-CLOSE-20 — 2026-12-20

Local, not committed. Argo closing pass: team defaults and team-field errors, first follow-up task on client creation with the next date from open tasks, legacy profile dates kept and convertible, completion from the first issue, activity from valid issue history with future dates flagged, Arabic labels for agency code, activity and completed, single status and error banners on owner pages, employee, role and scope in the grant preview, access tabs, folding permission groups and grouped client form. No migration, deployment or data change.

### ARGO-SPACE-2 — 2026-12-18

Local, not committed. Argo role homes replace the temporary landing: the sales workspace and "My day" routing, the client directory with cards and table, stage board, profile, form, notes, monthly performance and follow-up centre for Owner and staff. Requires migration 000092. No deployment, import or real grants.

### ARGO-SPACE-1 — 2026-12-18

Local Argo workspace switch, localized grant summary and owner access management. Requires migration 000091. No deployment.

### CAL-MEET-GUESTS — 2026-12-16

تنبيه إعادة الربط على صفحات الأونر. دعوة حتى 20 بريداً مختلفاً من نموذج الاجتماع، مع تعديل القائمة والإلغاء عبر Google Calendar وإخفاء قائمة الضيوف. تجنب تكرار الإرسال بالتحقق من نسخة الحدث وبصمة الحقول المرسلة.


## 2026-12-15 — CRM-UI-DEC15: قائمة موحدة وسطح عاجي وتفاعلات خفيفة لكل الأدوار (محلي، غير ملتزم)

- قائمة الفريق (موظف، رئيس قسم، HR، المالية) مجمّعة على نمط الأونر (D-289): «تقريري اليومي» ثم الرئيسية، ثم «الفيزا»/«الحجوزات»/«المالية»/«أرغو» و«يوم العمل» و«الخدمات والحساب». الروابط وأعلام عرضها كما كانت في `staff/layout.blade.php`، ومجموعة الرابط الواحد تظهر رابطها مباشرة. أُضيف `aria-current` لرابطي مستلمي المالية وتسليم إشعاراتها لرئيس الحجوزات كبقية الروابط.
- جزءا Blade مشتركان `layouts/partials/workspace-nav` و`workspace-nav-link` يرسمان قائمتي الأونر والفريق؛ بيانات قائمة الأونر ومجموعاتها وخصائصها دون تغيير. نقطة تنبيه للمجموعة المطوية التي يحمل أحد روابطها عداداً ظاهراً، ونص مخفي لقارئ الشاشة.
- `public/css/workspace-interactions.css`: خلفية عاجية `#F7F4ED` بشبكة ذهبية أصلية 5%، بطاقات بيضاء، هوفر ذهبي ومؤشر نشط في القائمة، إيماءات أيقونات، رفع البطاقات القابلة للنقر، لمعة وضغط الأزرار الأساسية، تمييز صفوف الجداول، فتح لطيف للإفصاحات، تأكيد النتيجة بعد الإرسال، دخول الصفحة؛ كلها خلف `prefers-reduced-motion:no-preference` ومع مكافئ تركيز.
- `public/js/workspace-interactions.js`: عدّ تصاعدي بصري لأرقام `.visa-workspace-number` الصحيحة مع قراءة الرقم النهائي، رنين الجرس عند ارتفاع عدد غير المقروء فقط، وزر إخفاء لرسالة النتيجة دون إخفاء تلقائي.
- `vuexy-workspace.css`: لون الصفحة `#F7F4ED` والورق أبيض، وقواعد أيقونات المجموعات لكل الأدوار. `argo.css`: هوفر أرغو وعلامته النشطة على كل عمق بعد دخول روابطه مجموعتها، ورأس مجموعته أزرق. `vuexy-workspace-menu.js`: اسم المجموعة في نتائج البحث من عنوانها فقط.
- ترجمة `workspace_navigation` ومفتاح `caesar_ui.dismiss` بالعربية والإنجليزية. اختبارات `WorkspaceNavigationTest` و`WorkspaceInteractionsStyleTest` و`workspace-interactions.test.cjs`.

2026-12-14 — ARGO-CI-557 — تحديث composer.lock فقط ضمن قيود المشروع لمعالجة تنبيهات CommonMark وCarbon وLaravel وGuzzle وPint مع الاعتماديات اللازمة. لم تتغير إعدادات الفحص أو كود التطبيق.

## 2026-12-14 — ARGO-INCIDENT-TICKETS: بلاغات أعطال أرغو لرؤساء الحجوزات (محلي، غير ملتزم)

- ترحيل `089` إضافي: ستة جداول `argo_*` (D-288).
- `app/Argo`: `ArgoAccess`، `ArgoTickets`، `ArgoRecipients`، `ArgoMailboxes`، `ArgoDelivery`، `ArgoMailServer`، `ArgoImapClient`، `ArgoMailFailure`، `ArgoFiles`، `ArgoReminders`.
- `ArgoController` و`ArgoSettingsController` تحت `staff/argo` (السجل، الإنشاء، التفاصيل، الحالة، إعادة الإرسال، حفظ النسخة، المرفقات، التذكير، المستلمون، ربط الصندوق وفصله).
- `config/argo.php` (الخادم والمنافذ ثابتة، الإرسال معطل افتراضياً)، قرص `argo_files` الخاص، و`mailbox_password` في `dontFlash`.
- الواجهات: `resources/views/argo/*` وبريد `mail/argo-ticket`؛ قسم «أرغو» في قائمة رئيس الحجوزات فقط؛ `public/css/argo.css` (ثيم مقيد بـ`workspace-theme-argo` ونافذة التذكير) و`public/js/argo-reminder.js`؛ صنف الثيم في `layouts/workspace` عند `$workspaceTheme`. ترجمة `argo` عربية وإنجليزية.
- اختبارات: `ArgoMailTest` و`ArgoViewsTest` (Unit)، و`ArgoTicketsHttpTest` (MariaDB) مع `tests/Support/ArgoSmtpFake` و`ArgoImapFake`.
- `mariadb-contract.yml`: 89 ترحيلاً و97 جدولاً، خطوة معزولة لـ089 (11 مفتاحاً أجنبياً RESTRICT و16 قيد CHECK)، تحقق إزالة الجداول عند `migrate:reset`، و`--step` +1 عدا التراجعين المتتاليين.
- لا اعتمادية Composer جديدة ولا تغيير في `composer.lock` أو إعداد البريد العام أو مسار المالية.

## 2026-12-07 — OWNER-INTERFACE-REFRESH: الواجهات المشتركة ونظرة المالك (محلي، غير ملتزم)

- الشعار: `public/ui/vuexy/brand/emblem.webp` مقصوص من `brand/logo.webp` (sha256 `6aa75e96…c6c7`) بالمربع x=245 y=97 590×635 بشفافية محفوظة وWebP دون فقد (sha256 `3613ae77…8fda`). يستخدمه شريط القائمة الجانبية وصفحات الدخول وغطاء تحميل المالك؛ بقي الأصل للبريد وملفات PDF وصفحة المرجع.
- الدخول: حُذف شرح حفظ كلمة المرور ومرجعه `aria-describedby` ومفتاح الترجمة؛ بقي «تذكر رمز الحساب» وحقول autocomplete. رسمة الدخول وخلفيتها دون تغيير بانتظار الأصل.
- الشريط العلوي المشترك (`layouts/workspace`): كحلي بتدرج خفيف ونص فاتح، بحث أفتح قليلاً محاذٍ لبداية السطر والعدسة في نهايته، مبدّل لغة نصي مضغوط يحافظ على المسار والاستعلام، اسم المستخدم دون رمز الحساب، وأيقونة شخص عامة. أزيل زر «تحديد الكل كمقروء» من الشريط وبقي بنص ظاهر داخل قائمة الإشعارات؛ بُسّط `owner-notification-menu.js` وحُذفت مفاتيحه غير المستخدمة.
- `App\Identity\AccountName`: عرض فقط، يضيف «أ. » مرة واحدة في العربية مع fallback للغة الأخرى ولا شيء للفارغ. طُبّق على التحيات والشريط وأسماء حسابات النظام في الشاشات (المنشئ والمنفّذ والمراجع ومن حفظ أو سلّم والمستلمين وأشخاص الدوام). لا يمس البيانات أو الحقول القابلة للتعديل أو قوائم الفلاتر أو البريد أو الملفات أو التدقيق أو أسماء العملاء والمسافرين والموردين.
- نظرة المالك: حُذفت تسمية «لوحة المالك» وسطرها، و«أداء الشركة»، وحلقة الفيزا المنتظرة، و«نتيجة التذاكر العادية» و«الساعات المعتمدة» (ومعها رسم JS الخاص بها). البطاقات أولاً بإدخالات يوم دمشق من `ExecutiveSummary::forOwner()['today']` (فيزا وتذاكر عادية ونقل بري بفلاتر الفترات نفسها، ومن سجّلوا دواماً في يوم العمل الحالي عبر `AttendanceTotals::peopleOnWorkDate`) منفصلةً عن الجلسات المفتوحة الآن. التقرير الشامل بوضع `compact` في `_headline` على النظرة فقط: يوم التقرير بصيغة d/m/Y وسطر «آخر حفظ HH:MM · الموظف» مع بطاقات مملوءة وفواصل بين العملات. الرسم بعرض كامل باسم «ملخص الأداء العام» وأزرار خدمات `aria-pressed` تعيد الرسم دون تحميل. «يحتاج انتباهك» قسم كامل العرض.

## 2026-12-08 — DEPARTMENT-DAILY-REPORTS: «تقريري اليومي» وتقارير الأقسام للأونر (محلي، غير ملتزم)

- ترحيل `088` إضافي: `department_daily_reports` (D-287).
- `app/DepartmentReports`: `DepartmentReportAccess`، `DepartmentReportFacts`، `DepartmentDailyReports`، `DepartmentReportPayload`، `DepartmentReportDocument` (DOCX داخلي)، `DepartmentReportWorkbook` (XLSX)، `DepartmentReportFiles`، `DepartmentReportMail`.
- `DepartmentDailyReportController` (`staff/daily-report`) و`OwnerDepartmentReportController` (`owner/department-reports`)، ومدخل الرئيسية في `StaffController`.
- الواجهات: `resources/views/department-reports/*` وبريد `mail/department-report`؛ «تقريري اليومي» أول عنصر في قائمة الكاتب وبطاقته في الرئيسية؛ «تقارير الأقسام اليومية» في مجموعة «اليومي» لقائمة الأونر. ترجمة `department_reports` عربية وإنجليزية. شعار PNG للـWord من `logo.webp` في `resources/brand/`.
- اختبارات: `DepartmentReportFilesTest` و`DepartmentReportViewsTest` (Unit) و`DepartmentDailyReportsHttpTest` (MariaDB)، وتحديث أعداد روابط قائمة الأونر في `OwnerNavigationTest` و`ReferencePresentationTest` و`VuexyWorkspacePresentationTest`.
- `mariadb-contract.yml`: 88 ترحيلاً و91 جدولاً، خطوة معزولة لـ088، و`--step` المطلقة +1 (التراجعان النسبيان كما هما).
- لا اعتمادية Composer جديدة ولا تغيير في `composer.lock`.

## 2026-12-07 — FIN-ANNUAL-WORKBOOK: مصنف مالي واحد لكل سنة (محلي، غير ملتزم)

- ترحيل `087` إضافي: `finance_annual_templates` و`finance_annual_workbooks` و`finance_annual_days` و`finance_annual_day_metrics` (D-286).
- `FinanceDailyReportWorkbook::readDay` و`annual`: قراءة صف يوم من مصنف سنوي بهوية تاريخ المصنف وموضع الأسماء الصارم، وتحقق القالب لكل أيام السنة؛ مؤشر الإيرادات الاختياري مع `CRM_REVENUE_DATE` (D-1). مسار القراءة اليومي دون تغيير.
- `FinanceAnnualReports`: إنشاء مصنف السنة مرة واحدة، تسجيل فتح اليوم، الأرقام المجمّدة لكل يوم وإصدار، التسليم الصريح المجمّد، والتقديم للمالية والأونر. `FinanceDailyReports` يوجّه التواريخ المغطاة بالقطع السنوي ويجمع المؤشرات والقائمة من المسارين.
- `FinanceDailyReportTemplates::provisionAnnual` وأمر `finance:annual-workbook-template` (القطع المتعمد)، وأمر `finance:annual-workbook-sample` يكتب القالب الاصطناعي من `FinanceAnnualSampleWorkbook`.
- `DepartmentFileAccess`: منح مجموعة المالية للمصنف السنوي وإخفاؤه ومجلده عن الملفات الإدارية.
- الواجهات: بطاقة اليوم بالمصنف السنوي والتسليم، جدول «أيام المصنف السنوي» منفصلاً عن «التقارير اليومية»، موقع اليوم في صفحة المحرر، حالة التسليم والفرق اللاحق والإيراد بتاريخه في المؤشرات، وحالة التسليم في قائمة الأونر. مسار `staff/finance/daily-report/{date}/submit`.
- `mariadb-contract.yml`: 87 ترحيلاً و90 جدولاً، خطوة معزولة لـ087، و`--step` المطلقة +1.

## 2026-12-06 — OWNER-NAV-OVERVIEW: قائمة الأونر المجمّعة وترتيب النظرة العامة (محلي، غير ملتزم)

- قائمة الأونر: «نظرة عامة» ثم «اليومي» (التقويم، الدوام، التكليفات، التعاميم)، «العمليات» (الفيزا، الحجوزات، النقل البري)، «المالية» (التقرير الشامل، التقارير السابقة، ثم تقارير الفيزا والحجوزات المالية وتسليم الإشعارات ومستلمو المالية)، «إدارة الشركة» (الموارد البشرية، إدارة الأقسام، حسابات الفريق، التقارير، الملفات الإدارية، المحادثات الإدارية، سجل التدقيق، جلساتي، الإعدادات). مجموعات Vuexy بأزرار `aria-expanded` تتبع فتح القائمة، تفتح مجموعة الصفحة الحالية فقط، وتظهر كلها دون JavaScript؛ بحث القائمة يجد الروابط المطوية ويذكر مجموعتها. الشكاوى والملخصات تبقى تبويبات HR.
- النظرة العامة: أُزيلت البطاقة الترويجية وقائمة الاختصارات المطوية المكررة للقائمة؛ «أداء الشركة» أولاً، ثم مؤشرات التقرير الشامل بالقالب نفسه، ثم بطاقات الفيزا (جديد، بانتظار الرئيس، تحديثات بانتظار القرار) والحجوزات (تذاكر عادية ونقل بري للفترة) وHR (على رأس العمل الآن، آخر ملخص أرسله HR، شكاوى جديدة كعدد فقط)، ثم «وصول سريع» من قائمة واحدة قابلة للتعديل، ثم الشارتات والتفاصيل كما كانت. اللوحات تظهر أيضاً عند تعذر الملخص أو رفض فلتره.

## 2026-12-05 — FIN-DAILY-REPORT: «التقرير الشامل» وأول شاشة لمساحة المالية (محلي، غير ملتزم)

- تقرير يومي واحد لكل تاريخ دمشق من قالب معتمد يجهّزه المشغل بأمر `finance:daily-report-template` (ترحيل 086)، يُحرَّر بـONLYOFFICE عبر الملفات الإدارية وإصداراتها وحفظها القائم مع منح لمجموعة المالية وانضمام إلى الجلسة المشتركة، ومخفي عن شاشات الملفات الإدارية؛ لا يُستبدل أي ملف سابق.
- ثلاثة مؤشرات (الصناديق، الحسابات المصرفية/الإلكترونية، صافي ربح العمليات) من نتائج الصيغ المحفوظة بأسماء `CRM_*` المعتمدة، مجمّدة لكل إصدار، لكل عملة منفصلة، مع فرق العملة نفسها عن اليوم السابق؛ الخطأ والذاكرة المفقودة أو القديمة والقالب غير المعتمد تُعرض كحالة لا كصفر.
- رئيسية المالية تبدأ بتقرير اليوم ثم المؤشرات ثم خلاصة الصندوق وأحدث غير المقروء؛ قسم قراءة للأونر في صفحة «المالية» مع عرض ONLYOFFICE موقّع بلا حفظ وتنزيل. تحديث `mariadb-contract.yml` لـ86 ترحيلاً و86 جدولاً. [البطاقة](../00-context/FIN_DAILY_REPORT.md).

## 2026-12-04 — HR-WORKSPACE: رئيسية HR وملخص اليوم للمدير وإعادة بناء الشكاوى (محلي، غير ملتزم)

- رئيسية HR تبدأ بدوام اليوم دون لوحة الترحيب: على رأس العمل الآن وقسمه من الجلسات المفتوحة الفعلية (والعابرة لمنتصف الليل)، ونشاط يوم العمل المفتوح والمغلق من قراءة واحدة (`AttendanceToday`). زر «إرسال ملخص اليوم» يجمّد اللقطة في `attendance_day_summaries` (ترحيل 085) ويُنزّل XLSX ويرسله مرة واحدة إلى بريد الأونر الموثّق مع حفظ نتيجة الإرسال، وأرشيف للأونر للقراءة فقط (D-284).
- الشكاوى: تصنيف ومرفق خاص اختياري، استلام HR وطلب توضيح ورد الموظف وملاحظات داخلية وإغلاق بنتيجة، وعرض الأونر للقراءة فقط مع بقاء الشكوى المخفية دون هوية (D-283، ترحيل 084 إضافي). تحديث `mariadb-contract.yml` لـ85 ترحيلاً و83 جدولاً. [البطاقة](../00-context/HR_WORKSPACE.md).

2026-11-24 — الملفات الإدارية: أُتيح لدور HR قراءة ملفات ومجلدات فريقه دون تغيير صلاحيات الكتابة أو قراءة الأقسام الأخرى. تنظيم عرض الأونر حسب الأقسام باقٍ.

## 2026-11-22 — CAL-GOOGLE-MEET: روابط Google Meet لاجتماعات التقويم (محلي، غير ملتزم)

- ربط الأونر لحساب المنظّم الواحد (OAuth مع PKCE وحالة لمرة واحدة مربوطة بجلسة الأونر، تحقق المنظّم المضبوط، refresh token مشفر)، ونوع `meeting`، وجدولا `google_meet_connections` و`google_meet_events` في الترحيل 080، وأمر `calendar:google-meet-sync`، وزر الانضمام، وخيار «البدء الآن». تحديث `mariadb-contract.yml` لـ80 ترحيلاً و75 جدولاً مع نقطة 080 معزولة. [البطاقة](../00-context/CAL_GOOGLE_MEET.md).

2026-11-21 — توسيع الملفات الإدارية لتشمل الفيزا والحجوزات والموارد البشرية مع عزل ملفات الأقسام، وإبقاء عناوين المالية السابقة عبر إعادة توجيه، وإتاحة ملفات مسؤول الموارد البشرية الشخصية.

## 2026-11-20 — FIN-ADMIN-FILES: الملفات الإدارية للمالية بلا ماسح على Staging وتوافق ONLYOFFICE (محلي، غير ملتزم)

- وضع Staging صريح `DEPARTMENT_FILES_UNSCANNED_STAGING` معطّل افتراضياً: الإصدارات الجديدة تُتاح موسومة «غير مفحوص» (شاشة، ترويسة تنزيل، تدقيق) دون أي حكم ماسح؛ القديمة والمرفوضة تبقى مغلقة؛ ترحيل 078 يضيف `unscanned_at`.
- ONLYOFFICE: قراءة التوكن من `AuthorizationJwt` و`Authorization`، `nbf`، مفاتيح `crm-df-`، HTTPS فقط للخادم، رابط مصدر 10 دقائق مربوط بالجلسة وانتهائها، عدم الإقرار بحفظ لم يُخزَّن مع إبقاء فشل الشبكة قابلاً لإعادة المحاولة، status 7 لا ينهي الجلسة، فتح أحدث إصدار فقط ورفض الحفظ المتعارض، وتنبيه للمنشئ وتدقيق لفشل الحفظ.
- الأونر: فلتر القسم والمنشئ في الملفات الإدارية. إزالة تكرار أمر `department-files:scan`. تحديث `mariadb-contract.yml` لـ78 ترحيلاً مع نقطة 078 معزولة. [البطاقة](../00-context/FIN_ADMIN_FILES.md).

## 2026-11-20 — FIN-REPORTS: تقارير المالية الرسمية (محلي، غير ملتزم)

- «تقارير المالية» في شريط المالية بثلاث بطاقات رفع (يومي/أسبوعي/شهري)، وفلتر النوع والتاريخ، وآخر ما رُفع، وسجل الأحدث أولاً بالرافع ووقت الرفع، وتنزيل مرفق لكل الفريق.
- بند «المالية» في شريط الأونر يفتح صفحة التقارير نفسها للقراءة والتنزيل حسب الفترة.
- الأسبوع من السبت إلى الجمعة بطرفيه المعروضين؛ لا استبدال لأي تقرير؛ تخزين خاص في ثلاثة مجلدات ثابتة؛ بلا ماسح أو وسم «مفحوص». الترحيل 077 وتحديث بوابة MariaDB. [البطاقة](../00-context/FIN_REPORTS.md).

## 2026-11-19 — FIN-WORKSPACE: قسم المالية (محلي، غير ملتزم)

- قسم `FINANCE` بحسابات موظف ورئيس، وصندوق «المالية» في الشريط الجانبي (الكل/الفيزا/تذاكر الطيران) يعرض التسليمات القائمة للقراءة مع حالة البريد الفعلية والمبالغ والتفاصيل المجمّدة، وقراءة شخصية و«تحديد الكل كمقروء»، وبحث برقم الطلب/التذكرة والعميل وPNR ومرجع الحجز. بطاقة غير المقروء في الصفحة الرئيسية. لا إعادة إرسال أو تعديل.
- الدوام والتقويم لحسابات المالية بالقواعد الحالية (اختبارات جديدة فقط).
- «الملفات الإدارية» للمالية: مجلدات بمستوى فرعي واحد، رفع وإصدارات، قراءة الرئيس للفريق، وصفحة الأونر المجمّعة حسب القسم مع الإصدارات والتدقيق؛ مدخل «الملفات» عند الأونر يفتحها. الفحص قبل الإتاحة وONLYOFFICE خلف نقاط ربط معطلة افتراضياً.
- الترحيلان 075 و076. [البطاقة](../00-context/FIN_WORKSPACE.md).

## 2026-11-17 — TKT-PDF-INTAKE: مرجع الحجز وقراءة PDF التذكرة (محلي، غير ملتزم)

- حقل «مرجع الحجز» اختياري مستقل عن PNR في الإنشاء وتصحيح الرئيس والتفاصيل والقائمة، ويدخل في بحث القائمة وتصحيحات الرئيس وتقرير الحجوزات ضمن الصلاحيات الحالية، وفي لقطة المراجعة وإشعار المالية عند وجوده. الترحيل 074 دون backfill.
- قسم اختياري في شاشة إنشاء التذكرة يقرأ ملف PDF محلياً ويقترح PNR ومرجع الحجز والمسافر والإقلاع لخمسة نماذج، مع جدول مراجعة لا يستبدل ما كُتب إلا باختيار الموظف، ورسائل للنموذج غير المعروف أو الممسوح أو المشفر أو غير المقروء. لا حفظ ولا إرفاق ولا إرسال أثناء القراءة. [البطاقة](../00-context/TKT_PDF_INTAKE.md).

## 2026-11-16 — ربط تقارير الأونر وتصحيح توقعات الفيزا (محلي)

- مدخل «التقارير» للأونر يفتح الآن التقارير القائمة للفيزا والحجوزات والدوام اليومي والشهري، بدلاً من رسالة أن المصدر غير مربوط. بقيت صفحات التقارير وصلاحياتها كما هي.
- حُدّث اختبار إرجاع حقول الفيزا وفق مسار التصحيح الحالي: الموظف لا يبدأ بتغيير مبلغ الاسترداد وحده، ورئيس القسم يمكنه إرجاع المبلغ الخاطئ المحدد. بقيت حقول الدفع المشروطة مجموعة واحدة عند الإرجاع.

## 2026-11-15 — ترقيم الموردين وقراءة الإشعارات (محلي)

- استبدال ترقيم Tailwind غير المنسق في صفحة موردي الحجوزات بترقيم النظام، وترقيم Bootstrap في اختيار مورد التذكرة والنقل البري.
- إضافة زر قراءة الكل بجانب جرس إشعارات Owner وStaff، مع إبقاء نطاق كل دور ومسار القراءة الحالي والتعامل الواضح مع نتيجة الإرسال غير المؤكدة.

## 2026-11-15 — إرجاع حقول الفيزا من رئيس القسم (محلي)

- صار بإمكان رئيس القسم إعادة حقول الطلب الخاطئة للموظف من مراجعة التعديل، حتى لو لم يغيّرها الموظف في المقترح. شاشة التصحيح تفتح المحدد فقط؛ طلب التعديل المعتاد ما زال للمورد وحالة الفيزا.
- أُعيد عرض حقول التصحيح وموافقة تغيير العملة عند الحاجة، مع إبقاء سجل المقترحات والنسخة المعتمدة كما هما إلى أن يُقبل التصحيح.

## 2026-11-15 — S19-VISA-UX-FOLLOWUP (محلي، لم ينشر)

- حصر طلب تعديل موظف الفيزا بالمورد والحالة ومبلغَي الاسترداد عند الحاجة، مع إبقاء المقترحات التاريخية للقراءة والقرار.
- تقليل ازدحام فلاتر الفيزا وتوضيح خطوة الموظف التالية، وحصر خيارات الكاش حسب موقعه، واستبدال الأيقونات التي لم يكن لها رسم محلي.
- تنظيم ملف تقرير الفيزا المالي بعناوين وفلاتر وأعمدة واضحة لكل عملة، دون تغيير مصدر الحسابات.

2026-11-15 — S18-RES-REPORTS الدفعة C مرشح محلي غير مثبت: فلاتر `creator` و`payment` (`cash_payment|installment`) و`finance` (`waiting|sent|failed|none` وفق `ReservationWorkspace::FINANCE_GROUPS` على آخر إشعار بحسب `record_version` ثم `id`) تطبق على الجدولين وتنتقل إلى روابط التصدير، والقيمة غير الصالحة تُسمّى ولا تُصدَّر. قائمة الموظفين محصورة بنطاق القارئ. جدول «حسب الموظف والعملة» لكل قسم في الصفحة وPDF، ويذكر PDF الفلاتر الجديدة. لا كتابة ولا تغيير مخطط. صُحح فهرس عمود العملة في تأكيد CSV النقل البري (8 لا 9) في الاختبار فقط.

2026-11-15 — S18-RES-REPORTS الدفعة B مرشح محلي غير مثبت: مسارا تصدير `/staff/reservations/report/export/{pdf|tickets-csv|ground-csv}` لرئيس RESERVATIONS و`/owner/reservations/report/export/{…}` للأونر، بالفلاتر المتحقق منها نفسها؛ الفلتر غير الصالح يعيد إلى الصفحة ولا يصدّر القيم الافتراضية، ولا مسار للموظف. `ReservationReport::exportForHead/exportForOwner` يقرأ كل الصفوف تدريجياً (500 لكل دفعة) داخل التحقق نفسه، والملف يكتمل قبل انتهائه. PDF (mPDF وخط IBM Plex Sans Arabic المضمّن، بلا CDN وبمنع أي جلب) يعرض القسمين منفصلين ومجاميع كل عملة لكل السجلات وصفوفاً مجمعة حسب العملة، بحد 1000 صف لكل قسم مع عدد المطابق/المعروض/المحذوف وتحذير عند الحذف، والصفحة تعرض التحذير نفسه. CSV بـUTF-8 مع BOM وأسطر CRLF، مبالغ DECIMAL نصية كما هي مع عمود العملة، المعرفات بلا تحويل، وحماية من حقن الصيغ (= + - @ وأشكالها العريضة حتى بعد مسافات أو محارف تحكم، والنص غير الصالح UTF-8)، والسالب العشري يبقى رقماً؛ يُكتب إلى ملف مؤقت خاص في `storage/app/private/reservation-report-export` ويُحذف بعد الإرسال أو عند الفشل. لا بريد ولا جدولة ولا ترحيل؛ لم تتغير دورة التذكرة أو التصحيح أو إرسال المالية.

2026-11-15 — S18-RES-REPORTS الدفعة A مرشح محلي غير مثبت: تقرير حجوزات للقراءة فقط `/staff/reservations/report` لرئيس قسم RESERVATIONS الفعّال ضمن قسمه و`/owner/reservations/report` للأونر على مستوى الشركة مع فلتر قسم. قسمان منفصلان للتذاكر والنقل البري، أساس الفترة `created_at` بتوقيت دمشق (شهر أو من/إلى بلا حد طول)، مجاميع SQL لكل عملة على كل السجلات المطابقة مع فصل العمليات العادية عن الاسترداد، وصفحات مستقلة لكل قسم. التذكرة المصححة تعرض قيمها الحالية ووسم «مصححة» وآخر وقت تصحيح وعدد التصحيحات من `reservation_revisions`. القيم غير الصالحة تُسمّى في الصفحة مع الفترة المطبقة. لا تصدير ولا تقارير مجدولة ولا ترحيل؛ لم تتغير مسارات التذاكر أو النقل أو المالية.

2026-11-15 — أُضيف مدخل «تصحيح التذاكر» لرئيس قسم الحجوزات مع قائمة تختصر الوصول للتصحيح وفحص صلاحية الرابط مباشرة؛ تصحيح الأونر الاستثنائي بقي في مساره. لم يتغير حفظ التذاكر أو إشعار المالية.

2026-11-14 — S16-VISA-CATALOG-IMPORT مرشح محلي: أمر `visa:import-legacy-catalog` مع `LegacyCatalogDump` و`LegacyCatalogImport` لاستيراد الدول والأنواع والخدمات والموردين من dump النظام القديم. dry-run افتراضياً؛ `--apply` يتطلب SHA-256 الملف واسم قاعدة البيانات، ويعيد التخطيط تحت أقفال الصفوف ويُدخل الجديد فقط في معاملة واحدة، ويرفض كل شيء عند أي مشكلة. الصفوف والمعرفات الحالية لا تتغير، ومعرفات المصدر تُستخدم لربط الدولة فقط. الخدمة 7 «نقل بري» مستبعدة، والخدمات المستوردة `requires_transport_route=0`، وفئة الخدمة وبريد/هاتف المورد لا تُنقل. بعد المراجعة: حدث نظام واحد `visa_catalog.legacy_import` في `audit_events` بلا actor، يحمل SHA-256 الملف والأعداد فقط، يُكتب في المعاملة نفسها ويجعل الاستيراد لمرة واحدة (نفس الملف: لا شيء يُكتب؛ ملف آخر: رفض)، مع قفل `GET_LOCK` بلا انتظار ضد التزامن. الـdry-run يعرض حالة الـmarker. لا يُكتب سجل لكل صف في تاريخ الكتالوج. لا ترحيل أو بيانات حقيقية مستوردة.

2026-11-14 — تصحيح VR1: عند اعتماد رفض قابل للاسترداد تُفحص مبالغ الاسترداد في مسارها الخاص، ولا تُرسل إلى مدقّق حقول الطلب الأساسية. تحدّث قفل Composer إلى Laravel 13.42 وlaravel/prompts 0.3.27 لإزالة التنبيه الأمني؛ لم تتغير بيانات الطلبات أو قاعدة البيانات في هذه الدفعة.

2026-11-13 — S15-VISA-FIN/VR1 مرشح مصدر: أضيف مبلغَا الاسترداد إلى الرفض القابل للاسترداد منفصلين عن البيع والتكلفة، مع نسخ الاعتماد والتصحيح وإشعار المالية وعرض الطلب. حُفظت طلبات الإرث بلا تعبئة مبالغ مفترضة، وأضيف ترحيل073 بقيود زوجية وحارس تراجع للتاريخ. واجهة التغيير والتصحيح تُظهر الحقلين عند الحالة المعنية مع fallback دون JavaScript. Claude منفذ وCodex راجع وأصلح العرض/الحارس؛ MariaDB CI والنشر لم يتحققا بعد. تقرير الفيزا المالي VR2 منفصل.

2026-11-12 — S14-C2 مرشح محلي: ترتيب لوحة فيزا الموظف ورئيس القسم وفق مرحلة الطلب وصاحب الخطوة التالية، وإبراز التصحيح والقرار وحالة إشعار المالية. بقيت أعداد المراحل وروابط القوائم وإجراءات الصفوف وأقسام الأدوار الأخرى. تغييرات العرض والترجمة وCSS واختبارات العرض فقط؛ لا نشر.

2026-11-10 — تفاصيل الكاش للفيزا، مراجعة محلياً وغير منشورة: فروع سوريا وأربيل والإمارات مع تحقق الخادم وعرض التفاصيل في الطلب والمالية وفلتر الدفع. حفظ تفاصيل السجل السابق كغير مسجلة، وتوافق إعادة الأوامر والجولات المفتوحة القديمة دون توسيع صلاحياتها. ترحيل إضافي072 دون تعبئة تاريخية،وقيد مطابق للفروع ورفض rollback يفقد بيانات. بقيت بوابات الفحص السابقة مع بوابة جديدة. قبول قاعدة البيانات والتصميم والمتصفح والنشر منفصلة،ولا واجهاتCأو تقويم ضمن هذا الإنجاز.

2026-11-09 — S14-A محلي غير منشور: تحديث الحالة أو المورد دون اعتماد أولي، مع بقاء قفل التعديل المقبول ودعم الاعتماد الأولي التاريخي وإعادة أوامره المكتملة دون إرسال جديد. رُفعت بوابة الاعتماد الأول من العرض والأوامر الجديدة، وصُحّحت تسمية إعادة طلب ونصوص الانتظار المالي. ملخص الرئيس يجمع أحدث حالة إرسال لكل طلب باستعلام مشتق مستقل عن الحالة التجارية. لا schema أو backfill أو بيانات حية متغيرة؛ الكاش والواجهات الجديدة والتقارير لم تبدأ. مراجعة Codex استلزمت أيضاً تصحيح تجهيز اختبارDB وفق قيود التواريخ؛ التحقق الفعلي ينتظرCI.

2026-11-08 — S13-N1 محلي قيد المراجعة: قائمة إشعارات الموظف بنفس مكوّن الأونر، مع روابط staff آمنة وآخر5إشعارات شخصية وحالة واضحة. علامات منفصلة لتحديث التقويم والإرسال الذي يحتاج متابعة والفيزا المُرجعة، على الموبايل والقائمة الجانبية. قراءة التحديثات لا تُنهي حدثاً مالياً أو متابعة رحلة. جرس Owner يبقى تقويماً فقط. لا جداول جديدة أو تحويل لقراءات قديمة، ولا نشر بعد.

2026-11-08 — S13-V1 محلي، قيد المراجعة وليس منشوراً: أزيل إجراء إتاحة مرفقات الفيزا اليدوي من صفحات المراجعة والتعديل. الملفات pending_scan تستخدم تلقائياً ضمن استثناء Staging الحالي فقط، وتبقى غير مفحوصة مع منع Production والحجر والمحذوفات. فحص البصمة والحجم والمحتوى الفعلي عند التنزيل والإرسال باقٍ. لم تتغير جداول أو سجلات قديمة أو لقطات مالية، وبقي مسار الإتاحة القديم للتوافق فقط. التقويم والشيفتات والإشعارات الجديدة ليست ضمن هذا التنفيذ.

2026-11-05 — OWN-SEC-SYMFONY: تحديث Composer محدود للحزم http-foundation وhttp-kernel وrouting إلى8.1.11 لمعالجة ستة تنبيهات أمنية جديدة. لم يتغير composer.json أو منطق التطبيق أو الاختبارات أو الصلاحيات. مراجعة مستقلة قبل وبعد التعديل؛ audit المحلي بلا تنبيهات. لا يُعد ذلك نشراً أو إثباتاً لاستغلال سابق، والفحوص الكاملة وCI تُسجّل عند انتهائها.

2026-11-04: أُعيد تنظيم عرض الأونر محلياً باستخدام مكونات Vuexy المشتراة. صارت المؤشرات مختصرة، والمقارنة بالشارتات، وتوزيع مراحل الفيزا بدونات معنونة من الأعداد الفعلية. نُقلت التفاصيل الطويلة والفلاتر والاختصارات إلى أقسام قابلة للفتح، وصُححت الأيقونات ومحاذاة حقول الدوام. لا بيانات وهمية في التطبيق ولا جمع بين العملات أو تغيير للمنطق والصلاحيات. المرشح غير منشور وينتظر إقفال التحقق البصري ثم CI/MariaDB.

2026-11-04 — نُفذت دورة التصدير اليدوي للدوام للمراجعة: طلب محفوظ يمنع التكرار، تجهيز مباشر للخفيف وخلفي للأكبر أو الأثقل، صفحة متابعة وتنزيل خاص لصاحب الطلب، وإعادة محاولة محدودة. تنتهي صلاحية البايتات بعد7أيام ويبقى التاريخ. للموظف إشعار جاهزية أو فشل؛ الأونر يتابع من صفحة تقاريره دون تغيير جرسه. أُصلحت بالمراجعة عدادات التنظيف، وقيودNULL للملف، وتصدير الشهر الشخصي لرئيس القسم، ورابط رجوع الموظف. هوية المصدر تؤخذ من الحساب المقفول ضمن لقطة العامل. لا تغيير بمعادلات الدوام أو المالية أو التقويم، ولا نشر بعد؛ قبول MariaDB الجديد مطلوب.

2026-11-04 — حزمة ملفات التصدير جاهزة محلياً للمراجعة النهائية: لقطة خاصة من بيانات الدوام المصرح بها، وPDF وExcel بالعربية والإنكليزية من اللقطة نفسها. يحمل التقرير هوية الشركة والمصدر والنطاق والوقت. تبقى القيم المجهولة مختلفة عن الصفر، والإضافي مستقلاً عن الأساسي. أصلح ترقيم الصفحات، واسم القسم يأتي من اللقطة لا من قراءة لاحقة.

الملفات عشوائية وخاصة خارج الأقراص المخدومة. PDF لا يجلب صوراً أو روابط من المستخدم، ونصوص Excel لا تتحول إلى صيغ. لم تتغير قواعد الدوام أو شاشاته أو مخططه. المكتبتان مقفلتان بالإصدارات المراجعة؛ قيدا `~8.3.1` و`~5.13.0` يحافظان على توافق نفس الإصدار الصغير ويمران فحص Composer الصارم. لم يُنشر شيء، وربط طلبات التصدير والخلفية والتنزيل والاحتفاظ سبعة أيام ما زال مطلوباً.

2026-11-04: أساس داخلي لبيانات تصدير الدوام اليومية والشهرية من القراءات المخولة نفسها، دون قواعد حساب مكررة. التقاط مؤرخ ومتسق ورفض عزل غيرREPEATABLE READ قبل تسليم صف، وتدفق يومي بصفوف مرتبة على دفعات100مع أسماء مقيدة. لاواجهةتصدير أو ملف جاهز بهذه الحزمة، ولا تغييرمخطط أو صلاحية أونشر.

2026-11-04: إظهار عدّ أيام الموظفين المثبتة بلا تسجيل ونطاق الإثبات في فترتي اللوحة، بالعربي والإنكليزي وبدون بطاقات أو أزرار جديدة. تحديث نص الأيام المجهولة لعدم نفي وجود السجل التاريخي. تصحيح fixture اختبار القسم المختلف باستخدام إقرار HR لجلسة منسية ثم إلغاء احتسابها مع بقاء التاريخ، لا تعديل قسم الحركات الأصلية مباشرة.

2026-11-04: إضافة بيانات أيام الدوام المثبتة بلا تسجيل إلى ملخص الأونر ورئيس القسم، بنطاق القسم التاريخي وفترتي المقارنة. الصفر لا يظهر إلا لفئة مثبتة؛ عدم وجود إثبات يبقى غير معروف. لا تغيير للواجهة أو الجلسات أو الشارتات أو الصلاحيات بهذه الدلتا، وقبول SQL ينتظر CI.

2026-11-03: قبول ATT4/ATT5 على6c82246 بعد نجاح General41610249569 وMariaDB41610249623 بكل103خطوات. أضيفت الأهلية المؤرخة والتذكيرات والتقارير اليومية/الشهرية، وصححت قراءة القسم وضمان عرض بيانات الحساب عند تعطل القراءة اللاحقة. ليس تصديراً أو نشر استضافة.

OWN3 منفذة ومراجعة محلياً، بانتظار CI: رسما Vuexy لأعداد الإنشاء وساعات الأساسي/الإضافي من الملخص المخول نفسه، مع AR/EN وعرض أفقي صغير وفشل آمن يبقي الأرقام والفلاتر. لا جمع عملات أو بيانات تجريبية في التشغيل، ولا تغيير للمجال أو الصلاحيات أو مخطط البيانات.76معاينة اصطناعية و144JS ناجحة؛ اختبارات DB لهذه الدلتا لم تُنفذ محلياً.

قبول دفعة الربط 2026-11-02: مصدر `a60f44c` ناجح في General41505294076 وMariaDB41505294436/job125482921519 بكامل101 خطوة. تغييرات الربط الموصوفة أدناه متحققة بهذا النطاق، لا «بانتظار MariaDB» بعد الآن. لا تغيير للاستضافة، ولا اكتمال لتقارير الدوام والأهلية التاريخية للأيام الخالية أو كامل الأونر.

## 2026-11-02 — لوحات الإدارة وربط الملفات المعلقة، بانتظار MariaDB

- الصفحة الرئيسية للأونر ورئيس القسم تعرض أرقام السجلات الحقيقية بفترة ومقارنة متساويتين، وكل عملة وحدها. الموظف وHR يحتفظان بواجهتهما وحدود صلاحياتهما.
- حساب التذاكر المعلقة يعيد استعمال تصنيف المرفقات المالي نفسه، بقراءة100 إشعار دفعة واحدة وحد أقصى11 snapshot لكل إشعار. لا فتح ملفات أو تعديل حالة الإرسال من اللوحة؛ metadata ليست إثباتاً لفحص الملف أو وصول البريد.
- فلاتر غير صالحة تبقى ضمن الصفحة، وفشل القراءة يظهر مرجعاً آمناً بدل أرقام صفرية. تاريخ المقارنة والعائدات والمبالغ الكبيرة تظهر دون خلط العملات أو تكسيرها. الحضور غير الموصول يبقى غير متاح لا صفراً.

## 2026-11-02 — ربط استثناءات الدوام، بانتظار التحقق المجمّع

- صار إعفاء اليوم يحتاج تغطية كل الأقسام المثبتة فيه، بحسب قرار المالك. ساعات العمل والإضافي والأصل لا تتغير؛ اليوم بلا سجل يبقى مجهول الأهلية.
- واجهة HR لإضافة العطل والاستثناءات وإلغائها بسبب موثّق مع بقاء التاريخ. اختيار الشخص يستعمل البحث الموجود، والأقسام متعددة الاختيار. الفشل يحتفظ بالاختيارات والنتيجة المجهولة تُستعاد أو تعاد بنفس المحاولة.
- أضيف وسم الإعفاء في ملخص اليوم، واختبارات DB/HTTP للربط والتراجع والصلاحيات والرد الضائع. لا ترحيل جديد ولا نشر؛ هذه ليست نهاية الدوام الكامل.

## 2026-11-02 — أساس عطل الدوام وأرقام لوحات الإدارة، ينتظر DB

- أُضيفت أوامر HR لإنشاء الاستثناء وإلغائه بسبب محفوظ، للشركة أو أقسام أو أشخاص؛ المحاولة والتاريخ والتدقيق تحفظ معاً. لا تعديل للحركات والساعات الأصلية ولا تحويل تلقائي لإضافي.
- أُضيفت قراءة الأونر ورئيس القسم للأرقام الفعلية، ومقارنة فترة مساوية وفصل العملات والتذاكر العادية والاستردادات والنقل، بصلاحيات تُراجع عند كل قراءة. لا واجهة مربوطة بعد، ولا ادعاء تقرير تاريخي مغلق.
- ما لم يربط يظهر صراحة: الدوام في اللوحة وحساب ملفات المالية المعلقة. لا يُعرض صفر افتراضي بدلاً من معلومة ناقصة. إزالة تكرار تعبير مراحل الفيزا تمت بإتاحة التعبير الأصلي نفسه دون تعديل قواعده.
- الترحيل68 جديد ومعزول؛ لا تعديل لأي ترحيل مقبول. لا نشر حي؛ القبول ينتظر MariaDB والرجوع والإعادة مع كل فحوص القديم.

## 2026-11-02 — قبول HRUI والعامل، ومرشح إشعارات67

- قُبل3c5d370 بفحصMariaDBالشامل98خطوة وGeneral؛ فحصHRقبلتخزينالمحاولة يمنعأنتركالمحاولةالمرفوضةحجباًلاحقاً.
- إشعاراتتسويةHRوالإغلاق24ساعةتكتبداخلنفسTXمعمراجعFKحقيقية،بلاSMTPوبدونتكرارعندreplay. الموقوفيحتفظبإشعاره،والـOwnerلايتلقىإشعاردوامشخصياًوفقD278.
- الموظفيجدإشعارهفيالمركزالحاليمعحالةقراءةشخصيةورابطملخصيوميعاد تفويضه؛جرسstaffيجمعالتقويموالدواموOwnerيبقىتقويمفقط. لااسملموظفأوسببHRفيلقطةالإشعارالعامة.
- مرشح67لميقبلعلىMariaDBبعد؛لاإنشاءاستثناءاتأوتذكيرغيابأوتقاريروصادراتفيهذهالدفعة،ولانشر.

## 2026-11-01 — مرشح واجهةHR وعامل24ساعة، غير منشور

- Claude نفذ عاملإغلاق محدوداً لكلuserفي معاملةمستقلة بعدقفلuserوقراءةUTC، حتىللحسابالموقوف أوالقسمغيرالنشط. الأمرattendance:close-overdue محصورlocal/testing/staging وجدولStagingكلدقيقة؛ لا دليلcronحي ولا إشعاراتمنهذاالعامل بعد.
- واجهةHR للفتراتالمنسية والتصحيح واعتمادالإغلاق وإلغاءالاحتساب، مع الأصلوالفعالوالسبب والتاريخ. ربطroutesوالقائمة خاصHR؛ مازالت معالجة استعادةالمحاولةبعدضياعالرد والمراجعةوالاختبارالفعلي جاريين، لا ادعاءاكتمال.
- تنظيفاتصالSMTPفيtearDownاختباراتالمالية، لا تعديلمسارالإرسالالإنتاجي؛ حارسمنعSMTPداخلDBtransactionمحفوظ.

## 2026-11-01 — مرشح backend تسويات HR66، غير منشور

- تصحيح البداية أو النهاية، إضافة فترة أو خروج منسي، اعتماد الإغلاق الآلي أو إلغاء الاحتساب؛ HR فقط مع السبب والنسخة والمحاولة الثابتة وتدقيق ذري.
- أصل الحركات يبقى محفوظاً؛ الوقت الفعال يحدد اليوم ومهلة24ساعة، وأساس الإغلاق الذي وقع فعلاً لا يتغير بتصحيح لاحق. الإقرار التاريخي للفترة المنسية لا يخلق أهلية عامة، والإضافي السابق يبقى عند إلغاء الأساسي.
- مخطط إضافي ذوFK مصدرية وحراسNULL، مع اختبارات الرجوع الآمن والتزامن. التنفيذ مرشح بانتظارMariaDB، وليس واجهةHR أو عامل إغلاق أو تقارير وصادرات مكتملة.

## 2026-11-01 — واجهة الدوام ATT1c، مرشح غير منشور

- Vuexy AR/EN بقراءة شخصية للموظف والرئيس، تقريرقسممنفصل، وقراءةHR/Owner دونأزرارتسجيل. شاشةيومومددأساسي/إضافيمنفصلة،وقيمغيرمحددةتبقىغيرمحددة.
- nativePOST/CSRF/PRG، محاولةثابتةومعالجةالنتيجةالمجهولةدونتكرارأوتسجيلoffline؛ comboboxواحدمخولللبحثبالأشخاصمعfallbackبدونJS، وحالاتفشلظاهرةبمرجعآمن.
- إصلاحbusyعندإخفاءالصفحةوإصلاحفشلتحميلالأسماء/الخياراتالذيكانيمكنأنيظهرفارغاً؛ دمجالتنقلوشكلجدولمجمعلمنعتكسيرالتواريخوالكلمات.
- الأساسوالأوامرe622759مقبولةفعلياً؛ واجهةATT1cبانتظارCI. تسوياتHR66مسودةمنفصلةغيرمقبولةبعدتوقفClaudeبحده،لاتدخلضمنهذاالالتزامأوحزمةرفع.

## 2026-11-01 — مرشح أوامر الدوام ATT1b-C، غير منشور

- تسجيل أساسي/إضافي وخروج محدد الجلسة/النسخة، وقت خادم بعد القفل، يوم وقسم أصليان، تدقيق وledger ذريان، replay للحركة الأصلية واستعلام محاولة شخصي.
- قراءة مخولة مستقلة عن التقويم، تلخيص مدد معتمدة فقط، لا تعويض النقص بالإضافي، ولا نقص مؤكد من يوم فارغ أو غير منتهٍ أو عرض قسم جزئي. للرئيس سجل شخصي صريح دون توسيع تقرير القسم.
- خدمة إغلاق24ساعة قابلة لإعادة الاستخدام، pending_review وصفر ساعات معتمدة؛ العامل والإشعارات وHR ما زالت لاحقة. اختبارات عملية تزامن/rollback ومرفقة ببوابات MariaDB strict. قبول الأساس f199efd لا يعني قبول هذا المرشح أو اكتمال الدوام.

## 2026-11-01 — أساس الدوام ATT1a، غير منشور وبانتظار MariaDB

- ترحيل65: حركات أصلية وجلسات، قسم تاريخي، مراجع FK مركبة وقيود الحالة/مصدر الوقت وفريدة الجلسة المفتوحة، مع رفض rollback عند وجود بيانات.
- WorkDate يحسب يوم دمشق06:00–06:00 من لحظة معطاة، ويعيد حدود UTC باستخدام IANA مع حدود الشهر والسنة وDST والتحقق من التاريخ.
- اختبارات وحدة ومخطط حقيقية، وربط CI بالترحيل65 مع إبقاء البوابات القديمة والرجوع وإعادة الإنشاء. لم تنفذ أوامر تسجيل أو واجهات أو تسويات HR أو نشر في هذه البطاقة.

2026-10-31 CAL2/CAL3 accepted source505dcd7684a1fecee7ac404ac0c1067c59a5c1b0: تقويمVuexy تشغيلي AR/EN مع نطاقات النشر/الرؤية وتدخلOwner المسبب؛ إشعارات ذرية مع استبعاد الفاعل ورسالة الاستبعاد العامة، قراءة شخصية وجرس، وصندوقOwner تقويم فقط. migration64 متحقق دون جدول جديد أو إضعاف المالية/النقل. General41237318689 وMariaDB41237318668 SUCCESS95خطوة؛ كل القديم والرجوع/الإعادة64 محفوظ. غير منشور، لا دوام أوSMTPحي. [التسليم](../00-context/S12_CALENDAR.md).

2026-10-31 CAL2/CAL3 مرشح غير منشور: إشعارات تقويم ذرية للجمهور الفعلي مع استبعاد الفاعل ورسالة استبعاد عامة، مركزOwner للتقويم فقط، علامة قراءة شخصية وجرس بعداد منفصل. واجهةVuexy month/week/day/list وnative forms/list، AR/EN/RTL، خيارات مستلمين محددة الصلاحية، CSRF/version/key/reason وحدود الوقت الأصلية. migration64 إضافي دون جدول جديد، قيود الأنواع القديمة محفوظة وrollback مملوء مرفوض. Claude تنفيذ الواجهة/المنتج ومراجعة مستقلة، Codex دمج وإصلاح وفحص. الدوام والبريد الحي والنشر خارج الدفعة. أدلة القبول الفعلي ما زالت منتظرة فيS12_CALENDAR.md.

2026-10-31 CAL1b accepted exactsource cfd17dad01311b39cafa2f04807dad239e10138b: reasoned Owner retarget to any scope, current publisher-only management, atomic update/cancel history/replay/audit, recipient-privacy correction, additive boundary63. General41230427348 and MariaDB41230427180 SUCCESS all94steps including old gates/isolated/full rollback/recreation. No deployment or operational calendar UI, notifications or attendance. D267/D268 recorded for next CAL2. [Checkpoint](../00-context/S12_CALENDAR.md).

2026-10-31 CAL1b candidate: update/cancel calendar commands with current-authority checks, expected-version locking, immutable origin, keyed replay, atomic revisions/audit. D266 Owner retarget across any scope requires human reason; additive migration63 separates current boundary from origin. Feed hides audience identifiers unless currently manageable. Claude implementation/review and Codex privacy corrections; actual MariaDB acceptance pending. No routes/UI/notifications/attendance/deployment. [Checkpoint](../00-context/S12_CALENDAR.md).

2026-10-31 CAL1a accepted c96d2df: General41188333271 and realMariaDB41188333290 SUCCESS(all93steps) including isolated andfullrollback/recreation. Calendar creation/read foundation only; no operational UI, updates/cancellation, notifications or attendance yet. D265 now fixes creator-only management with reasonedOwner intervention and participants equal recipients. No hosting deployment. [Checkpoint](../00-context/S12_CALENDAR.md).

2026-10-31 S12-CAL1a candidate: scoped Calendar creation/read foundation, genuine session checks, safe keyed replay, atomic first revision/audit, bounded Damascus feed, private audience identifiers, additive migration62 with guarded rollback. No operational calendar route/UI/notification, edit/cancel command, attendance or deployment yet. Claude input implementation and independent static review; Codex integration/verification. [Current evidence and checkpoint](../00-context/S12_CALENDAR.md).

2026-10-31 S11 accepted source `74417713581424a76eb68ddbab083a3dd2aed4ca`: quiet Visa workspace, responsive/bidi fixes; scoped D263 unknown/attachment attention with no duplicate resend; guarded, reasoned Visa administrative correction with immutable history/audit and dedicated finance mail, safe supersession of fully failed notices, unchanged approved files. Claude majority implementation/Codex independent review, fixes and acceptance. General41184471640 and MariaDB41184471649 SUCCESS all91steps, old gates and61migrations preserved. No hosting deployment, new schema/dependency or broad security-audit claim. [Evidence and remaining boundaries](../00-context/S11_LIVE_FEEDBACK_FIXES.md).

2026-10-31 S11 local candidate, not accepted or deployed: quieter active Visa home with one primary action, responsive wrapping/bidi fixes; D263 scoped finance attention for unknown outcomes and held/unavailable ticket files without duplicate resend or scan bypass; current-recipient home warning; reasoned locked Visa administrative corrections with immutable versions/audit, distinct frozen finance mail and safe replacement of fully failed notices only. Existing employee workflow remains locked. No schema/dependency change. Approved files remain unchanged in administrative correction. Strict MariaDB gates added before/after recreation; live/database acceptance remains pending. [Evidence and limits](../00-context/S11_LIVE_FEEDBACK_FIXES.md).

2026-10-29 S08 accepted `3db335c86df5ac48fa43cbb98a73802b55d0ef91`: scoped reservations summary, reduced home actions, Visa/Reservations finance mail identification, head-only supplier lifecycle preserving history, one-field ticket supplier chooser, automatic Staging-only test-file eligibility under the existing flag. CI40846452870/MariaDB40846452910 SUCCESS all88steps, old gates and61migrations preserved. Claude majority implementation, Codex review/fixes/verification. No new migrations/dependencies, no deployment/live-delivery claim; passenger defaults were preexisting and regression-tested. [Evidence](../00-context/S08_LIVE_FEEDBACK.md).

2026-10-29 S08 candidate, not accepted/deployed: scoped reservations workspace counts, single primary home action, distinct Visa/Reservations finance subjects/body, head-only unused supplier deletion and active/inactive management, ticket combobox supplier choice, and automatic Staging-only unscanned test-file eligibility under existingflag. NoDDL orProductionbypass; realfile/frozenhash/recipient/retrysafety remain. Passenger defaults already existed; regressioncoverage added. Local gates and remaining strictMariaDB acceptance in [S08_LIVE_FEEDBACK](../00-context/S08_LIVE_FEEDBACK.md).

2026-10-28 S1-T accepted runtime08c65b6, General40761237716/MariaDB40761237756(job123073415688) SUCCESS all85steps with old gates and fullrollback/recreate61. Includes per-file staging ticket release, scoped downloads, creation/correction finance labels, controller locale fix and MIME-only security patch8.1.10. GitHub artifact downloaded and independently verified; no hosting upload/activation. Ground correction postponed underD-261, preserved outside this candidate. [Evidence](../00-context/S07_TICKET_STAGING_FILES.md).

2026-10-28 S-07-S1-T candidate: ticket/refund per-file Staging-only head release, private scoped downloads and shared financial sender/preparation accepting exact released pending bytes with unscanned labels. Default off, Production refuses, frozen recipients/data and genuine scanned-file removal proof retained. Claude implementation/Codex review fixed missing bundled icon and download locale. Ground correction excluded and preserved in its original worktree under D-261. Local checks pass except a baseline Windows duplicate-zip warning; actual CI/MariaDB acceptance and hosting activation pending. [Contract](../00-context/S07_TICKET_STAGING_FILES.md).

2026-10-28 S-07-R1 accepted `26cf8fb`: scheduled12/24-hour ground reminders and shared Vuexy center with personal follow, current-scope details, stale reminder protection and fair waiting for active recipients. General40675265744/MariaDB40675265785(job122771933583) SUCCESS, all83steps including old gates and full rollback/recreation to60; reminders79/2076 initially/after recreation. Original9f13795 run hit the15-minute CI deadline without an observed test failure; only the job deadline was raised to20, with no removed gates. Claude-majority implementation/Codex review and fixes. Ground correction and whole-bookings test remain; no WebPush or deployment. [Evidence](../00-context/S07_GROUND_REMINDERS.md). Candidate notes below are historical.

2026-10-28 S-07-R1 candidate: bounded scheduled ground reminders, shared notification center and own follow acknowledgment, real scoped links and home/bell entry. Claude-majority implementation reviewed/fixed by Codex; stale snapshots cannot be followed or mixed with current passenger details, no-recipient reminders wait fairly, historical UTC input remains valid. Compact Vuexy AR/EN/mobile presentation verified; MariaDB59/60 and complete regression/rollback acceptance pending. No WebPush implementation, ground correction, whole-bookings completion or deployment. [Evidence](../00-context/S07_GROUND_REMINDERS.md).

2026-10-28 S-07-U1/F1 accepted `26a38a6`: Ground Vuexy create/list/detail, scoped search/paging, optional private files, atomic frozen financial notice and shared delivery/tracking/retry/alerts. General40651154660/MariaDB40651154688(job122691268251) SUCCESS including all previous gates, isolated58 and full rollback/recreation. Codex reviewed Claude-majority implementation; fixed Owner search/tracking, frozen file identity, filename-check collation and test fixtures without removing cases. Ground correction/reminder worker and whole-bookings test remain; no deployment. [Evidence](../00-context/S07_GROUND_FLOW.md). Candidate note below is historical.

2026-10-28 S-07-U1/F1 candidate: Vuexy Ground create/list/detail AR/EN with real filters, shared supplier search, scoped staff/head/Owner reads, optional private pending files, and atomic frozen financial creation notice. Zero-file mail due immediately; file notices wait for genuine readiness, shared retries/tracking/alerts retained. Codex reviewed Claude deliveries and fixed Owner search, tracking links, frozen-file integrity and date-boundary filtering. Migration58/CI acceptance pending; no deployment, ground correction/reminder worker or whole-bookings completion. [Contract](../00-context/S07_GROUND_FLOW.md).

2026-10-28 S-07-C1 accepted `e6246c4`: internal ground transport schema55–57, exact ground validation, independent GRD counter and atomic idempotent command/order/audit/outbox. Ground routes use TEXT storage limits rather than an unverified name-length cap; UTC lower bound and deterministic buffered-worker test barrier reviewed. General40583230747/MariaDB40583230838 SUCCESS,136/1289 x3 and all previous gates/rollback/recreation retained. Claude majority implementation/Codex review and fixes. No HTTP/UI/attachments/finance/reminder/correction or deployment. [Evidence](../00-context/S07_GROUND_CREATION.md). Candidate note below is historical.

2026-10-27 S-07-C1 candidate0202294: internal ground transport schema55–57, exact field validation/GRD numbering/idempotent atomic creation and bounded audit/outbox. No HTTP/UI/finance/files/reminder/correction or deployment; real MariaDB acceptance pending. Claude majority implementation, Codex review and boundary fixes. [Contract](../00-context/S07_GROUND_CREATION.md).

2026-10-27 S-06-O1 accepted runtime `5e4f1df`: exceptional Owner air-ticket list/detail/correction through real Owner sessions and the existing Vuexy form/history/atomic correction pipeline. Original identity/department and financial ownership retained; no Owner create/supplier management. Role-neutral ticket correction mail intro and reservations-scoped Owner toolbar search; no Visa workflow change. General40578125499/MariaDB40578125565 SUCCESS;9new cases397assertions initially and after recreation, all old gates passed. No deployment or whole-reservations completion. [Evidence](../00-context/S06_OWNER_TICKET_CORRECTION.md).

2026-10-27 S-06-U1 accepted `4ddbe65`: reused Vuexy ticket form for head correction, private file additions/logical removals, scoped readable revision history, financial before/after currencies and historical-file scan proof. Mobile heading/amount wrapping corrected. General40479098851/MariaDB40479098819 SUCCESS, backend28/911 and HTTP8/282 initially and after recreation, isolated54 79/2612 and all previous gates passed. No deployment or whole-bookings completion. [Evidence](../00-context/S06_TICKET_CORRECTION_UI.md).

2026-10-27 S-06-C1 backend accepted `ebca621`: head-only atomic ticket/fare correction, immutable revision54 and correction finance notice, latest financial state/retry/alerts and previously available file readiness fix. General40474067957/MariaDB40474068114 SUCCESS with all old gates. No correction HTTP/UI, file mutation, Owner exception or deployment. [Evidence](../00-context/S06_TICKET_CORRECTION.md).

2026-10-26 S-05-F1 accepted `f0fc0db`: immutable shared finance creation notices for all five air-ticket operations, typed real references, head recipient/tracking/retry access, fair file-readiness preparation, creation-specific branded AR/EN mail and safe employee status. No head approval copied from Visa; no SMTP inside save, unscanned-file bypass or deployment. Claude majority implementation, Codex completion/review and real integration verification. General40310001924/MariaDB40310001925 SUCCESS. [Scope and limits](../00-context/S05_TICKET_FINANCE.md).

2026-10-26 S-04-U2 accepted `8c35df0`: full General and actual MariaDB gates passed including strict screens/uploads, concurrency, rollback and recreation. Creation UI/private files/scoped read/search/supplier-add card is closed; financial delivery/corrections/ground transport and hosting remain separate. [Evidence](../00-context/S04_TICKET_FORM.md). The pending candidate below is now accepted.

2026-10-26 S-04-U2 مرشح8c35df0: ربط Vuexy AR/EN لإنشاء تذكرة عادية/ريفوند، قائمة وتفاصيل مقيدتين، بحث وفلاتر حقيقية، موردون قابلون للبحث بصفحات25 وإضافة الرئيس، ودفعات ملفات native تحفظ خصوصياًpending_scan مع التذكرة ومنع التكرار. يتضمن إصلاح البحث المشتركD257 فيad92989. Claude أغلب التنفيذ وCodex مراجعة/تصحيحات/تحقق. General ناجح وMariaDBقيدالفحص؛ لا نشر أو مالية تشغيلية أو تنزيل/ادعاء فحص. [النطاق](../00-context/S04_TICKET_FORM.md).

2026-10-26 S-04-C1 accepted59ccc0c: real transactional ordinary/refund ticket persistence, permanent TKT numbering, active creator/supplier checks, replay/conflict protection with restrictive command FK, bounded loss audit and one creation outbox intent. Claude majority implementation/Codex review and test-fixture corrections. GeneralCI and actual MariaDB including initial/isolated/full recreation successful. Not an operational HTTP form, attachment pipeline, financial sender or hosted release. ../00-context/S04_TICKET_CREATION.md.

2026-10-26 S-04-DB1: restrictive MariaDB supplier/ticket/fare-line schema for ordinary tickets and both refunds, with legacy text bounds enforced by TicketInput. Claude implementation/Codex review; exact8dffa33 GeneralCI and actual MariaDB including three schema passes and all old rollback gates successful. Storage foundation only, no save endpoint or hosting migration/deployment. ../00-context/S04_RESERVATION_SCHEMA.md.

2026-10-25 S-04-U1 local: operation labels/order matched legacy, reusable Vuexy financial-input component with exact client preview, explicit currency-bearing ordinary loss warning/confirmation, and separate refund fields. Codex completed timeout recovery/review and corrected numeric/count/icon/contrast issues. No form endpoint/save/deployment. ../00-context/S04_TICKET_FINANCE_UI.md.

2026-10-25 S-04-RF1 local: full/partial refunds added to ticket input using exact supplier-minus-customer math, zero ordinary fares/no fabricated rows, shared input checks and no required original ticket. Ordinary negative confirmation stays ordinary-only. No schema/form/save/financial delivery/deployment. ../00-context/S04_TICKET_INPUT.md.

2026-10-25 S-04-T2: ordinary-ticket input normalization now calls TicketFares, validates independent payment/client axes, explicit Damascus time and loss confirmation, with field-keyed AR/EN errors. Codex review preserves legitimate name joiners while refusing bidi overrides. No endpoint/form/schema/save/deployment yet. ../00-context/S04_TICKET_INPUT.md.

2026-10-25 S-04-T1: added pure ordinary-ticket fare calculations for direct totals and passenger-category unit fares, preserving exact amounts and distinguishing unit/category totals. No runtime caller, booking form, persistence, refund flow or financial delivery yet. Claude implementation/Codex review; local evidence ../00-context/S04_TICKET_FARES.md.

2026-10-25 S-04-H0/V-UX3c local candidate: D-257 single shared-header request search, separate sidebar menu filtering, drawer input focus and Escape regressions; existing scopes/GET/backend unchanged. Claude majority implementation, Codex review/fix and local verification. No reservation domain implementation or deployment. Evidence ../00-context/S03_VISA_STAGING_FEEDBACK.md.

2026-10-24 نشرStagingلـUX3بإيصالالمستخدم:6a703ed2533a-b6c5c06fbd985b476d65ed45f2fe76d1،السابقة546f628محفوظة،البصماتمطابقة. دخولعامAR/ENوأصولواجهةوحدودزائرنجحتبـHTTP؛تجربةالحساباتوالماليةلاحقاًبعدفحصالإعدادات. لاترحيلاتجديدةولاإغلاقللفيزاأوالشيت. التفصيل../00-context/S03_VISA_STAGING_FEEDBACK.md.

2026-10-24 V-UX3b accepted6a703ed: ملخصاتوقوائمفعليةمقيدةبالصلاحيات،إظهارالإرجاعوإعادةالتصحيح،بحثوفلاترطلباتحقيقيةوالـOwnerللقراءةفقط،وحقولالنقلمجموعةسياقيةعندالرئيس. أصلحتالمراجعةالبحثالعربيمعASCIIوأيقوناتوضيقالبحثوالتباينوالتكسير،دونتغييرسياسةالدخولأوالماسحأوالاعتمادوالإرسال. CI/MariaDBناجحتانوالحزمةمفحوصةمحلياً،لانشر. الدليل../00-context/S03_VISA_STAGING_FEEDBACK.md.

2026-10-24 V-UX3b implemented candidate: real scoped employee/head workspace counts and returned/resubmitted queues, separate native request search and functional filters/pagination, Owner all-department read-only list, contextual head route-field group. Claude majority implementation/Codex independent review and UI repairs; no schema/permissions/commands/sender changes. Actual DB/full CI acceptance pending; not deployed. Evidence ../00-context/S03_VISA_STAGING_FEEDBACK.md.

2026-10-24 V-UX3a source8e0d62f متحقق: تفاصيل مشتركة أوضح للموظف والرئيس مع عزل اتجاه الأرقام، مورد مطلوب للإنشاء الجديد فقط مع المخرج المخصص وحفظ توافق القديم/replay، تحذير خسارة مشتق دون منع الحفظ، إيضاح خدمات النقل وإخفاء سياق مسار فارغ في التصحيح، ونصوص جاهزية/مالية موافقة للتنفيذ. Claude أغلب التنفيذ وCodex مراجعة مستقلة وتحسين التباين والنطاق؛ CI/MariaDB ناجحتان. [الأدلة والمتبقي](../00-context/S03_VISA_STAGING_FEEDBACK.md). لا نشر أو إغلاق للفيزا؛ V-UX3b مساحات العمل والبحث تالية.

2026-10-24 V-BASIC2 متحقق على546f628: ملفات تصحيح/تعديل خاصة بسياق مقترح، تصريح رئيس محدد ومدقق بملفات اختبار علىStaging فقط دون تغيير نتيجة الفحص، تنزيل مخول ووسم البريد، ترتيب الاعتماد الأول قبل التعديل وفرق أسماء الملفات في البريد. GeneralCI/MariaDB ناجحتان ومراجعة Claude المحددة بلا blockers؛ [الأدلة والحدود](../00-context/S03_VISA_BASIC_FILES.md). لا نشر أو DDL أو تنظيف حي ولا اكتمال أساسي منشور.

2026-10-23 V-BASIC1 accepted83b3bf9: اعتماد الطلب الأول وإشعاره المالي وزرVuexy وجسر التعديل بعده متحققة بـCI40017091744/MariaDB40017091860. لا ترحيل أو نشر؛ التالي فجوات المرفقات والتوافق واختبار الدورة وفق S03_VISA_INITIAL_APPROVAL.md. سجل المرشح أدناه تاريخي.

2026-10-23 V-BASIC1 مرشح: اعتماد إداري أول بواسطة رئيس القسم، قفل النسخة وإشعار request ذري، دعم العامل/التتبع/الإعادة/التنبيهات للحدث الجديد، زر Vuexy AR/EN وحالة إرسال صادقة، وجسر طلب التعديل بعد الاعتماد الأول. لا ترحيل أو نشر؛ القبول التشغيلي ينتظر CI/MariaDB. النطاق والنواقص في ../00-context/S03_VISA_INITIAL_APPROVAL.md.

2026-10-23 V-FIN2e-b accepted5790847: durable worker-derived financial failure event/inbox snapshots and all-delivered matching-attempt resolution, preserving history/read state and delivery outcomes. GeneralCI39974249389/MariaDB39974249342 SUCCESS;15actualDBcases590assertions initial/full. Onlyapproved_change, no notification UI/Push/otherproducers/hosting/fullvisa completion. [Evidence](../00-context/S03_FINANCE_ALERTS.md).

2026-10-23 V-FIN2e-b candidate: durable worker-derived financial failure events and deduplicated localized inbox snapshots, separate post-delivery transactions, all-delivered matching-attempt resolution preserving history/read state.15newDBcases await actualCI; no notification UI/Push/otherproducers/hosting/fullvisa claim. [Scope/evidence](../00-context/S03_FINANCE_ALERTS.md).

2026-10-23 V-FIN2e-a accepted eb392c6: shared failureevent/inbox storage with durable identities, independent read/resolution and protected history/rollback. GeneralCI39966552449/MariaDB39966552402 SUCCESS,42cases283assertions fourpasses. No producer/worker/UI/Push or hosting completion. [Evidence](../00-context/S03_FINANCE_ALERTS.md).

2026-10-23 V-FIN2e-a candidate: shared notification_events/user_notifications persistence only, independent userread/sharedresolution, durable identity/history and protectedrollback. No producer/worker/recipientselection/UI/Push/live change. [Scope/evidence](../00-context/S03_FINANCE_ALERTS.md).

2026-10-23 V-FIN2d-c2 accepted d0a6c73: purchasedVuexy inline head/Owner manualretry controls, reason/audit bridge, honest server-derived status/counts and safe uncertain replay. GeneralCI39961166858/MariaDB39961166872 SUCCESS,3actualHTTP183assertions initial/full;48syntheticbrowsercasespass. No alerts/otherproducers/fullvisa/hosting completion. [Evidence](../00-context/S03_FINANCE_RETRY.md).

2026-10-23 V-FIN2d-c2 candidate: purchasedVuexy inline manualretry controls/Ownerreason and server-derived queue/attempt status, safe boundedJS feedback and exact uncertainreplay. Existingbackend/auth/schema/oldtests unchanged; actualDB/visual acceptance pending. [Evidence](../00-context/S03_FINANCE_RETRY.md).

2026-10-23 V-FIN2d-c1 accepted f2e4422: protected head/Owner retryPOST JSON transport,6actualHTTPcases591assertions initial/full, GeneralCI39956130223/MariaDB39956130331 SUCCESS. No UI/buttons/alerts/hosting completion; existingbackend/auth/schema unchanged. [Evidence](../00-context/S03_FINANCE_RETRY.md).

2026-10-23 V-FIN2d-c1 local candidate: thin protected head/Owner POST retry JSON bridge with honest command/replay responses and safe failure states,6realHTTPDBcases pendingCI. Existing services/auth/schema/views unchanged; UI/hosting separate. [Evidence](../00-context/S03_FINANCE_RETRY.md).

2026-10-23 V-FIN2d-b accepted ed6986e: authorized head/exceptionalOwner manual finance retry command, atomic idempotency/audit and durable worker consumer.18actualDBcases850initial/854full assertions; CI39925800422/MariaDB39925800578 SUCCESS, oldgates preserved. No UI/buttons/alerts/otherproducers or hosting yet. [Evidence](../00-context/S03_FINANCE_RETRY.md).

2026-10-23 V-FIN2d-b local candidate: authorized head/exceptionalOwner manual retry command, atomic idempotent intent+audit and existingworker manualattempt consumption. Only confirmed exhausted failures, no delivered/unknown resend or automatic budget reset;18newDBcases require actualCI. UI/alerts/otherproducers/hosting separate. [Evidence](../00-context/S03_FINANCE_RETRY.md).

2026-10-23 V-FIN2d-a accepted a1994c1: durable manual financial retry intent schema,25DBcases158assertions three passes, GeneralCI39921097256/MariaDB39921097452 SUCCESS. No manualcommand/workerconsumer/UI or hosting yet. [Evidence](../00-context/S03_FINANCE_RETRY.md).

2026-10-23 V-FIN2d-a candidate: durable manual finance retry intent storage,25 schema cases and additive MariaDB gates. No runtime command/worker/UI or hosting change; actual DB CI required. [Evidence](../00-context/S03_FINANCE_RETRY.md).

2026-10-23 V-FIN2c accepted5c3bc60: purchasedVuexy scoped financial tracking read screens and safe history/pagination. Actual9HTTP470assertions twice, GeneralCI39918044404/MariaDB39918044342 successful. No manual retry/alerts/auth/schema/oldtest/hosting change. [Evidence](../00-context/S03_FINANCE_TRACKING.md).

2026-10-23 V-FIN2c local candidate: purchasedVuexy read-only financial tracking for scoped active VISA heads and Owner, safe translated recipient/attempt history, filters and independent pagination. No mail/manualretry/alerts/schema/auth/oldtest changes. ActualMariaDB still required. [Evidence](../00-context/S03_FINANCE_TRACKING.md).

2026-10-23 V-FIN2b accepted source920a006: approved-change financial sender, independent recipient attempts/retry/unknown/supersession handling, verified private attachment spools and branded AR/EN emails. GeneralCI39860841431/MariaDB39860841135 SUCCESS,17DBcases646assertions initial/full. No other finance producer/manualretry/tracking/alert or hosting completion claim. [Canonical evidence](../00-context/S03_FINANCE_DELIVERY.md).

2026-10-23 V-FIN2b local candidate: approved-change financial SMTP command, per-recipient automatic attempts/retries/unknown protection, private verified attachment spools and branded AR/EN frozen emails. Claude majority implementation, Codex independent review and supersession/canonical-path fixes. No new schema/oldtest/auth changes. Not yet accepted by actual MariaDB or deployed. Evidence and remaining Vuexy tracking/manualretry/alerts: [financial delivery](../00-context/S03_FINANCE_DELIVERY.md).

2026-10-23 V-FIN2a acceptedb4d9f0d: finance_delivery_attempts migration40,68actualMariaDBtests405assertions threepasses, generalCI/oldgates allSUCCESS. Per-recipient history/openattempt constraints and verified concurrency/rollback foundation only, no actualsender/SMTP/UI/alerts/hosting added. Claude majority implementation/Codex independent source/test/workflow review. Canonical S03_FINANCE_DELIVERY.md; fullvisa/Sheet remainsinprogress.

2026-10-23 V-FIN2a candidate: per-recipient delivery-attempt persistence migration40,68realMariaDBschema tests and strictinitial/isolated/fullworkflow gates. Oneopenattempt+sequence/actor/time/result/safeerror constraints, RESTRICThistory and populated-down refusal. Claude majorityimplementation/Codex independentreview; no oldruntime/tests changed, no financialsender/SMTP/UI/alerts/hosting completion. ActualCI pending. S03_FINANCE_DELIVERY.md.

2026-10-22 V-CHG3 verified b1f5681(runtime d8a0418): purchasedVuexy operationalchange employee/headHTTP/screens/comparison/immutablehistory/exactfilemetadata/actualfinancebadge. MariaDB39800596656 SUCCESS10HTTP548assertions twice; generalCI39800596397 allthreejobsSUCCESS, aggregateworkflowstatuspending. Claude majorityimplementation/Codex independentreview and actualscope+malformedinput/fixture fixes; no oldtest/schema/domain/auth/JS/CSS changes. Fullvisa/Sheetinprogress, no hosting or sender added. Canonical S03_VISA_CHANGE_UI.md.

2026-10-22 V-CHG3 localcandidate: scoped operationalchange readonlyprojection and employee/head HTTP+Vuexy AR/EN proposal/correction/review/history, exact currentfilemetadata and realfinance statusonly. Sharedreadiness extraction preserves existingqueue, smallnavigation/links and defaultfieldparameter. Claude majorityimplementation/Codex independentreview; real10newHTTPcases and strictinitial/full integration, no migrations/domain/auth/oldtests/JS/CSS changes. FullPHP/Node/Pint/140syntheticviewports green, actualMariaDB stillrequired; no hosting/fullvisa acceptance. S03_VISA_CHANGE_UI.md.

2026-10-22 V-CHG2 accepted54cb7bd: operational change commands/history/versionlock/replay/audit and same-transaction queued finance snapshots, note migration39. ActualCI39763457114/MariaDB39763457272 all green,46newDB1476assertions threepasses. Claude majority/Codex independent review; one new stale-role test expectation corrected to existing sessionlogin contract. No newHTTP/Vuexy/sender/hosting yet; fullvisa remainsinprogress. Canonical S03_VISA_CHANGE_COMMANDS.md.

2026-10-22 V-CHG2 local candidate: employee operational propose/resubmit and head claim/reject/accept backend with immutable decisions, shared guard, exact-version lock, scoped replay/audit and atomic approved_change finance/version/recipient/file snapshots. One note migration39 and AR/EN validation messages,46newDBcases/strictCI integration. Claude majority implementation and review-delta; Codex independent full source/gates and targeted static ACCEPT. No HTTP/Vuexy, attachment replacement, scanner, sender/retry/alerts/admin correction/void/archive or hosting in this slice. ActualMariaDB pending. S03_VISA_CHANGE_COMMANDS.md.

2026-10-22 V-FIN1b accepted3fe9910: three typed financial snapshot tables36–38 verified by116actualMariaDB tests704assertions three times, previous gates intact. ActualCI39757549536/MariaDB39757549381 SUCCESS; no producer/worker/realmail/UI/deployment added. Claude majority implementation/Codex independent integration and verification. S03_VISA_CHANGE_LIFECYCLE.md; older pending notes historical.

2026-10-22 V-FIN1b local candidate: three additive migrations36–38 for finance notification/version, per-recipient and attachment metadata snapshots, new116real-MariaDB schema cases and strict initial/isolated/full-recreation gates. No production service/worker/UI/SMTP or hosting changes. Claude majority implementation, Codex independent review and unsupported AUTO_INCREMENT-CHECK fix; targeted final static ACCEPT with source limits. Actual MariaDB acceptance pending. S03_VISA_CHANGE_LIFECYCLE.md.

2026-10-21 V-FIN1a: effective-dated event-specific financial recipients, one additive finance_routes migration000035, current active VISA-head add/end/history with idempotency/audit/concurrency guard, Owner read-only view and Vuexy AR/EN forms/navigation. Exact acceptedec51194/runtime9226a5c, actual14DB332assertions three passes and old gates intact. No actual financial producer/snapshot/SMTP/worker/retry or hosting activation. Evidence S03_FINANCE_RECIPIENTS.md.

2026-10-21 V-REV3: connected purchased Vuexy head entry-review queue/detail/return/claim/accept/reject-next-round and own employee selected-field correction, real round comparison/history, AR/EN and scoped navigation. Same-key replay survives committed/lost response and later acceptance; explicit empty fields survive Laravel null conversion. Exact accepted source2373382, evidence S03_VISA_REVIEW_UI_FINANCE.md. No financial event/operational approval/scanner bypass or hosting activation.

2026-10-21 V-REV2 backend accepted exactd20fd06 (runtime9876c67): current VISA-head access, shared catalog snapshot validation, transactional selected-field entry-return/resubmit/claim/accept/reject-new-round; stable request-scoped replay, immutable history/version and private bounded audit, status/locked-version boundary.48DBtests/1654assertions twice, CI39506421646/MariaDB39506421529 SUCCESS. No schema/UI/routes/notification/scanner/finance/hosting change. Card ../00-context/S03_VISA_ENTRY_CORRECTION.md.

2026-10-21 V-REV1 persistence accepted on3baccd1: five additive history/guard migrations000030–34,142realDB cases passing initial/isolated/full recreation, CI39499801119/MariaDB39499801006 SUCCESS. Corrected one test-fixture array-union override without weakening assertions. No review services/routes/UI or hosting activation. Evidence ../00-context/S03_VISA_REVIEW.md; full visa remains incomplete.

2026-10-20 V-REV1 candidate: five additive review-persistence migrations000030–34 for entry-correction rounds, change requests, versioned proposals, structured review fields and typed same-request active-review guards. Each proposal retains its own decision; approved request values are untouched. Populated rollback refuses history deletion. Tests/CI integration and independent source/MariaDB acceptance in progress; no services/routes/UI/scanner/finance/hosting change. Contract: S03_VISA_REVIEW.md.

2026-10-20 V-PAY1 accepted exacta83705d (D-251): cash location required for new cash; on_account/agency independent and distinct from legacy values; additive nullable historical location, immutable initial snapshot/read detail and Vuexy conditional controls/no-JS/pageshow. No old data conversion, scanner/finance or hosting changes. Claude scoped original/delta ACCEPT and independent Codex gates passed; CI39401427686+realMariaDB39401427646 SUCCESS including isolated/full rollback/recreation. Full parity gaps and delivery order: `../00-context/S03_VISA_PARITY_AUDIT.md`.

2026-10-19 UX1/UX2 accepted code d9582c0 after CI39225827259+strictMariaDB39225827232 (employee21/751 three passes, prior gates green) and Claude/Codex review. Package built/checked on CI; local artifact transfer incomplete and not usable for publication. No hosting, schema or live workflow changed; currentce0b9b3 retained. Canonical evidence/next gate S03_VISA_UX.md.

2026-10-19 local reviewed S03UX1/2: purchased Vuexy one-page request grouped by request/client-travelers/finance/attachments-notes, bounded active catalogue comboboxes with paging and two-character supplier search, session-isolated limiter, exact decimal profit preview and retained per-traveler inputs. No schema/domain save changes. Fixed touch More-button blur and stale-result navigation, retained but disabled inapplicable fields. Catalogue actions/rows no longer squeeze Arabic names or use nested scroll. Existing identity emails now multipart HTML+exact old plain text with embedded first-party logo; tokens/recipients/subjects/outbox/retry policies unchanged, no actual SMTP. Claude independent source review ACCEPT, Codex local/browser gates green; strict exact-source CI/MariaDB pending. Evidence S03_VISA_UX.md. No deployment/full-visa completion.

2026-10-18 S-03 V2-c accepted runtimece0b9b3: original Vuexy employee catalog picker/new request/private pending upload/own paginated list/detail/actual timeline AR/EN. Progressive real-byte upload, linked validation, honest unknown outcomes and explicit same-account CSRF renewal without changing key/values/files. Correct multipart envelope handling preserves unknown-field rejection. Scanner disconnected explicitly; no file download/ready/head/finance. CI39119500476+MariaDB39119500437 green; evidence S03_VISA_EMPLOYEE_UI.md. No new schema/backend business rules, hosting/legacy/account/mail changes, PR or merge.

2026-10-18 V2-c reviewed candidate: purchased Vuexy employee request selection/form/ownlist/detail/real status timeline, native+progressive private upload, retained command key on failure, linked inline errors and explicit same-account CSRF renewal without losing draft. Scoped read service,18realDB cases pending strictCI,15presentation+36Node and browser proof pass. No request backend/schema/vendor/live change or scanner/download/ready/finance. S03_VISA_EMPLOYEE_UI.md.

2026-10-18 V2-b ACCEPTED exactf5487349: idempotent VISA employee creation/private pending-only intake/independent VIS numbering/initial version+transition+audit; CI39073644662 and MariaDB39073644664 successful.101new backend cases/976assertions three DB passes, request-schema136/758 three and all previous gates preserved. Codex review findings corrected with Claude, no fake scanner/success or relaxed tests. No HTTP/UI/live schema/deployment yet; next separate purchased Vuexy employee UI. S03_VISA_CREATE_BACKEND.md.

2026-10-18 V2-b reviewed candidate: employee-only VISA create service with canonical input, keyed replay ledger, independent nonreused VIS allocation, private pending-only file intake, initial version/transition and bounded audit. Six additive migrations000023–28; no HTTP/UI/scanner/download/ready/finance path or live writes. Claude implementation and targeted fixes, Codex independent review/gates; exact-source MariaDB CI pending. Canonical S03_VISA_CREATE_BACKEND.md and D249.

2026-10-18 V2-a ACCEPTED exact152acf5: four approved request persistence migrations000019–22 and131realMariaDB schema cases/723assertions passed three times plus all previous gates; CI39070127199/MariaDB39070127154 successful. Currency padding guard, exact metadata byte ordering and historical prose-only scan finding resolved without runtime policy/test/scanner weakening. No request creation service/UI/file scanner or hosted migration/deployment yet. Next bounded create/command/identifier dependencies, private scanner before attachment enablement. Canonical S03_VISA_REQUEST_CREATE.md; finaldocs local-only.

2026-10-18 V2-a schema candidate: request/traveler/approved-version/state-transition migrations000019–22 plus131actualMariaDB constraint cases and preserved/shifted strict rollback gates. Exact status/mode/currency/snapshot/route/supplier/FK/JSON/passport/version rules, nonnegative DECIMAL18,3; no profit storage, employee create or unscanned readiness. Claude implementation+Codex review/local gates complete, exact-source CI pending. No UI/live DB/deployment changes; S03_VISA_REQUEST_CREATE.md.

2026-10-17 V1-c ACCEPTED exactaf26b97: new purchased Vuexy AR/EN catalog+scoped actual change timeline, protected native forms/search/parent picker/check/edit and original missing scrollbar dependency correction. CI39067024998+MariaDB39067025021 successful,78catalog DBtests1183assertions three times, all prior identity/recovery/rollback gates retained. Initial9530ee1 assembly omitted route file and failed; reviewed route delta included in corrective af26b97, no runtime/test weakening. No PR/merge/live migration/publish/accounts/mail changes; next V2-a and actual request lifecycle, not implemented. Final acceptance docs local-only.

2026-10-17 V1-c candidate: purchased Vuexy AR/EN catalog list/filter/paginated country selection/create/check/edit and real allowlisted per-entry change timeline. Current VISA-head server authorization preserved, no generic audit disclosure or request-stage fiction. Codex completed Claude watchdog handoff, fixed missing purchased scrollbar asset chain, mobile before/after/pagination and safe validation; Claude targeted ACCEPT. Local/browser gates pass; actual MariaDB HTTP acceptance pending. No hosting/live migration/account/mail changes. S03_VISA_CATALOG_UI.md.

2026-10-17 V1-b1 accepted exact0677d27: current VISA-head catalog management, Unicode comparison, bounded search/similarity, parent locking and atomic audit passed CI39062699382 and MariaDB39062699264.70schema+service DBcases/793assertions three passes; full previous identity/recovery/rollback contracts retained. No hosted/UI/request/schema-live changes. Next new Vuexy AR/EN catalog UI V1-c separately; no auto-start. Runtime branch pushed, not merged/no PR; final acceptance documentation local-only.

2026-10-17 V1-b1 catalog backend candidate: explicit current VISA-head authorization, global countries/types/services/suppliers create/update/order/status, Unicode comparison keys, bounded literal search/similar lookup, parent-country serialization and atomic audit. No deletion/country reassignment, schema/HTTP/UI/hosting changes. Claude implementation plus Codex independent review/local gates; strict MariaDB acceptance pending. Existing new Vuexy identity/workspace retained; Vuexy catalog UI is the next separate slice, not yet implemented.

2026-10-17 V1-a catalog schema accepted exacteae2cd4 after successful CI39020814007 and MariaDB39020813980:53new DBcases/265assertions before/after isolated/full recreation, previous identity/recovery/rollback contracts retained. This is catalog foundation only, not a functional visa UI/request flow; no hosting or live migrations. No V1-b started. Delivery plan and conditional Owner-recovery reminder recorded in S03_VISA_DELIVERY.md; local-only final documentation checkpoint after accepted source.

2026-10-17 S-03-V1-a local candidate: four visa reference catalog migrations (countries/suppliers/types/services), optional English names per D-149, scoped normalized-name uniqueness and restrictive country FKs, explicit service ground-route flag per D-159. Added guarded real-MariaDB schema tests and isolated/full recreation gates while retaining previous CI checks. Claude implements, Codex independently reviews/corrects canonical status checks and reruns local gates. No business records/UI/services/seed/live schema/publication in this slice; exact-source MariaDB acceptance next. Scoped delivery/checklist S03_VISA_DELIVERY.md also records human recovery acceptance and Owner reminder on visa close.

2026-10-17 recovery staging release163d3e9 activated after new private populated backup and only planned000014 migration under separate migration user. Current163d3e9846e8-1bf92b794d7806ed0058fc86c16ff9cd, previous1de63d4 retained; new recovery pages/UI/assets and existing-scheduler integration published. No runtime DDL grant, account reset, engine conversion, extra cleanup, cron/config/worker restart or legacy/Production changes. Operational checks passed; real-account/SMTP/protected visual acceptance pending. Final cPanel74.53%. S02_RECOVERY_PUBLISH.md.

2026-10-17 authorized staging maintenance: archived/compared and removed only three approved older releases and two duplicate candidate/ZIP pairs, preserving current1de63d4/previous87ff111/data/mail. Private deployment archive retained, cPanel133670/200000. Uploaded verified recovery bundle163d3e9 to private inbox only; received-not-activated. Backup/only000014 migration operator prepared/reviewed, awaiting human private credential input; application source/UI unchanged and no activation/DDL/real reset yet. S02_RECOVERY_PUBLISH.md.

2026-10-17 P4 self-recovery accepted exact163d3e9: CI38975826694 + MariaDB38975826615 all green. Full staff/Owner recovery, Vuexy AR/EN screens, private one-display code issuance/acknowledgement, safe bounded mail command/schedule implemented. Secret-scan synthetic fixture and DB test fault/log assertion corrected without weakening checks. Hosting unchanged; backup/new-table migration/publication is a separate gated step. HR/head admin reset deferred D-248. S02_RECOVERY_FINISH.md.

2026-10-17 P4 recovery candidate: shared purpose-bound staff/Owner reset engine, Owner email+code atomic recovery, private throttled HTTP flow, current-Owner one-display code issuance/save acknowledgement, bounded scheduled link/notice delivery and licensed Vuexy AR/EN recovery screens. Schema/business-role/login-factor unchanged, administrative reset still deferred D-248. Claude implementation + Codex independent integration/review; full local gates pass, actual MariaDB pending. No hosted/live/mail changes. S02_RECOVERY_FINISH.md.

2026-10-17 P3N/P3C exactc7f6bb5 accepted after Codex review, independent local gates and successful CI38970314902 + strict MariaDB38970314920. Backend notice delivery and Owner code issuance/count verified; public/Owner reset orchestration and scheduled delivery remain incomplete. No hosted change. Supersedes candidate entry below.

2026-10-17 P3N/P3C candidate: added bounded one-attempt staff password-change security notice delivery (no link/secret; lease fencing and strict current-recipient match) and current-Owner password-reauthenticated10-code issuance/rotation/count with hash-only persistence, retained history and atomic audit. Claude implemented, Codex reviewed and independently ran gates; exact-source MariaDB pending. No schema/HTTP/UI/scheduler/live changes; Owner email+code recovery and first-setup integration remain incomplete; HR/head reset stays deferred D-248. Cards S02_PASSWORD_RECOVERY.md and S02_OWNER_RECOVERY_CODES.md.

2026-10-17 P2 recovery candidate: Claude implemented staff token binding via Laravel authenticated encryption/current key, bounded once-only SMTP delivery, atomic token consumption/password+all-session invalidation/audit and queued security notice. Codex R1-R4 review fixes verified; shared SMTP/origin guard extracted without legacy verification semantics changes. Public routes/UI/commands/scheduler, notice delivery, Owner recovery and admin resets remain unimplemented. Local checks passed, strict MariaDB pending; no deployment or live account changes. S02_PASSWORD_RECOVERY.md.

2026-10-16 P1 recovery candidate: Claude implemented the seven-field password_reset_tokens migration and eligible-staff request enqueue with generic void outcomes, serialized replacement/cap and reference-only outbox events. Codex static review and local rerun passed; real MariaDB still pending. No public endpoint, mail delivery, token consumption, Owner recovery or administrative reset shipped. D-247/D-248 remain policy, not completed functionality. See S02_PASSWORD_RECOVERY.md.

2026-10-16 Vuexy parity correction accepted locally: restores original licensed sidebar/helpers ES modules, collapse/drawer and fixed56px toolbar, scoped menu suggestions/native account menu, approved brand tokens and honest unavailable cards. Owner/staff presentation only; no backend/schema changes. Claude805a4be7 ACCEPT after F1-F5. Original87ff111 was successfully hosted but rejected visually; this correction still awaits strict CI/publication. S02_VUEXY_PARITY.md and S02_VUEXY_PUBLISH.md.

2026-10-16 final Vuexy workspace87ff111a accepted/exact CI38819118510 and MariaDB38819118654 green. CI caught obsolete UI7 assertions in authenticated Owner/staff tests; test-only compatibility corrections independently reviewed, runtime unchanged and no security/skip/filter weakening. Immutable artifact available, no deployment/main merge or recovery implementation. Final evidence S02_VUEXY_WORKSPACE.md.

2026-10-16 S-02-VUEXY-WORKSPACE: shared purchased Vuexy vertical-menu/core/card/form presentation for actual Owner/staff home, Owner departments/accounts/one-time handoff, scoped own sessions and honest unavailable modules. Local font/logo/33 purchased icons, native no-JS mobile menu, RTL/LTR and busy/error/CSRF/session selectors preserved. Backend/routes/schema/config unchanged. Claude implemented four presentation tests, Codex reviewed; independent Claude runtime review and targeted optional fixes accepted. Local full gates pass; exact-source CI and hosted acceptance pending. No recovery/admin reset, operational module or live deployment completion claim. Evidence S02_VUEXY_WORKSPACE.md.

2026-10-15 first auth slice complete at runtime97bc64aa: Claude participated in Identity and HTTP tests; independent review accepted. Real PHP8.4/MariaDB gates now passed, including reconstruction; CI-discovered harness issues corrected without runtime/security/filter weakening. Documentation checkpoint only after tested source. No deployment, schema/account mutation or operational-shell/recovery completion claim. Evidence S02_VUEXY_AUTH.md.

2026-10-15 auth candidate implemented and independently reviewed locally; supersedes in-progress assignments below. Claude implemented Identity and HTTP/CI tests; Codex integrated Vuexy runtime and reviewed tests. Local gates pass with explicit614 environment skips; real MariaDB/exact CI pending. No hosting change or claim that operational Vuexy/team/recovery follow-up is complete.

2026-10-15 S-02-VUEXY-AUTH local candidate in progress, not published: role-neutral TeamLoginController and AccountLogin dispatch; Owner password-only login/activation/sessions under D-245, old TOTP-only HTTP endpoints/classes/views retired with historical database rows untouched and v2 proof/session purposes. Vuexy shared auth/setup/email presentation imported selectively with approved font/brand and native POST/CSRF/busy behavior. Former role GET entries redirect to canonical login; compatibility POSTs use the same server-side dispatcher. Staff activity reply now matches the status JSON consumed by the browser, and real page navigation touches idle expiry. HTTP test migration/independent review/real MariaDB gate pending. Team operational shell and missing recovery/admin-reset features are not declared complete. No hosting, live account or schema changes. See S02_VUEXY_AUTH.md.

2026-10-10 UI7 staging: source6c191781 independently accepted/exact CI green, immutable bundle and approved assets verified and published. Source Owner executive composition/auth/staff presentation installed, honest pending integration values. Two obsolete releases archived/removed with fresh approval; approved PHP worker refresh resolved stale UI6 rendering. No schema/account/mail/legacy/cron changes. Protected Owner sign-in acceptance deferred by user. Evidence: S02_UI7_REVIEW.md.

2026-10-10 UI7 candidate: literal approved simulator CSS/assets and executive composition ported into runtime Owner/auth/staff shells. Real forms, routes, CSRF and session controls retained; no fixture operations/counts/chart lines. Mobile four links plus native More; progressive tabs and password reveal conceal on submit/pageshow. Legacy auth CSS removed to prevent visual override. Independent re-review, exact-source strict CI and staging publication pending; no schema/users/hosting mutations. Review: S02_UI7_REVIEW.md.

2026-10-09 ORG1c-3/UI6 candidate: atomic verified-staff activation, separate non-TOTP login and guarded sessions, prepared-head waiting landing, Owner department activation with reason/audit, bounded staging-only verification schedule. Approved navy/gold/warm-white shared identity shell includes all current auth/setup states and Owner layout; no simulated metrics or operational modules. Existing Owner security preserved. Independent review post-lock expiry finding corrected; strict MariaDB and deployment pending. No live/schema/legacy modification.

2026-10-06 ORG1c-2 source13cd887 activated on staging by human trusted paste; matching receipt and fresh public new staff setup/email routes verified. Previous UI5 retained, Owner policy unchanged. No staff authenticator/codes, operational activation/session or administrative-reset implementation; no live user/schema/cron changes. Pause further feature work for Owner agreement.

ORG1c-2 reviewed code13cd887 accepted by Claude and all four CI workflows; verified immutable production bundle uploaded to private inbox, not activated. Browser control unavailable; operator trusted paste/receipt and final web checks remain. No changes to live application/data, credentials or Owner security; staff operational activation remains separate.

2026-10-06 ORG1c-2 email flow complete as candidate: shared locked challenge/delivery engines preserve Owner rules; staff isolated request/consume/SMTP worker and HTTP/UI with same-browser fragment links. AR/EN explain 24h password, separate15m session/link, one use, replacement,60sec/5hour. Shared icons/busy feedback, no staff authenticator/codes or operational activation. Claude review ACCEPT after test-only M1 correction; strict immutable final CI and staging checks pending.

2026-10-06 ORG1c-2a candidate: shared recovery-email challenge operations and restricted staff request/consume/proof refresh, event-isolated from Owner. D-241/D-242 approved; no activation, SMTP, HTTP, migrations or staging changes in this slice. Verification pending independent review and strict MariaDB.

2026-10-04 ORG1c-1 runtime acceptance closed: Claude ACCEPT and all eight CI checks green, strict MariaDB535/8273 twice. Shared-engine extraction preserves Owner authentication; existing concurrency worker resolved through container. Restricted first password slice only, draft PR37/not merged/deployed. Email, normal staff sessions and activation are next separate work. Final evidence checkpoint is local-only documentation.

2026-10-04 ORG1c-1: pending staff/head/HR restricted first login and permanent password change, separate staff HTTP/layout/guards, same lockout/password engines as Owner without changing Owner predicates. 15-minute session-bound HMAC, security mutation/dept checks and CAS, no secret flash, own bilingual icons/loading forms. Not staff email verification, normal session, activation or live deployment. Review/tests in S02_ORG1C_REVIEW.md.

2026-10-04 UI5 final: Claude immutable ace2efc..2b78606 ACCEPT/no must-fix; all eight checks green. Strict MariaDB500 tests/7590 assertions before and after recreation (run37192505667/job111407490553); Node5/5. PR36 merged main a378d8b. Runtime source2b786066f67e670e1e0dd332dfae819193fbdd45; bundle SHA2566a31519612d70478cae155745e4c05df6cf4282d7f213be3dcc5442665e5d89f; release2b786066f67e-2a11dafdb218d5aa2d7b50676213c365, environment_checks passed, previous ea4230e retained. Live initially served old PHP despite correct symlink/document root; view:clear alone insufficient. Owner explicitly approved account-level LiteSpeed detached-PHP restart through vendor .lsphp_restart.txt mechanism; no configuration/credential/security change. Browser then confirmed new hashed JS, busy forms, Tahoma and padded headings. Live AR/EN duplicate TEST_DEPT_01 stays on localized form with summary/inline error and retained input; existing inactive department preserved. Inactive-department employee rejected on accounts with retained fields and zero accounts created. Seventeen visible desktop nav/language icons measured21.6px; collapsed/expanded rail stable. Public root302/login200/up200/preview404/.env403. Viewport override attempted390px but actual browser remained1536px: mobile live acceptance NOT claimed; override reset. Screenshot ui5-live-department-error.jpg outside Git; browser left on clean Arabic departments. Supersedes pending UI5 checkpoints below. ORG1c/d staff login/activation remains separate.

2026-10-04 UI5: deterministic localized department/account validation destinations and whitelisted input; typed Owner reauthentication without copied form data; AJAX polling header and hashed JS; shared native-submit spinner/status and duplicate-click guard; padded icon panel headings, grouped fields, readable RTL font, centered stable rail icons and field/select error associations. No schema/auth policy/credentials changes. Tests and review tracked in S02_UI5_REVIEW.md; staging not yet activated.

2026-10-04 staging release ea4230e activated: UI4, Owner department creation/list and staff account creation/list (ORG1a/b), domain entry redirects to normal login. Removed earlier duplicate MAIL_MAILER/CRM_STAGING_IDENTITY_HTTP lines from private configuration with effective values unchanged and private backup saved. Existing Owner credentials, SMTP credentials, TOTP and database preserved; staff login/activation and operational metrics remain outstanding.

2026-10-04 PUBLISH1: domain root in local/testing/staging redirects to existing normal login with ar/en and no-store; valid Owner session continues through existing verifier to dashboard. Added domain/session regression coverage and departments/accounts to strict real-MariaDB CI filters. No staff authentication or schema/env/credential change. Includes locally accepted UI4 and ORG1a/b for the authorized staging release.

- 2026-10-04 ORG1b بعد المراجعة: بيانات صفحة التسليم تجهز قبل الحفظ، والرد يعرض الكلمة دون قراءات DB/جلسة بعد commit. قفل current-read لدور النظام عند أول إنشاء، وفحص ملفات الجلسة الفعلية واختبار انقطاع القراءة بعد تدقيق الإنشاء. Claude قبل الإصلاحات؛ لا قبول MariaDB أو نشر بعد.

- 2026-10-03 ORG1b محلي: قائمة وإنشاء حسابات الفريق للأونر، قسم ودور ثابتان، رمز CR/HR دائم وكلمة مؤقتة مجزأة لمدة 24 ساعة تظهر في رد POST فقط. يمنع منح Owner وHR خارج قسمه وحقول الحالة/الدور الداخلية، مع تدقيق ذري. الحساب pending بلا جلسة أو TOTP. الواجهة توضح أن دخول الفريق لم يفتح بعد؛ لا نشر أو حساب حي. اختبار MariaDB والمراجعة المستقلة مطلوبان.

- 2026-10-03 ORG1a محلي: إضافة إدارة الأقسام للأونر، عرض مقسم إلى صفحات ونموذج عربي/إنجليزي. الحفظ ينشئ قسماً غير نشط ورمزاً فريداً، مع إعادة فحص جلسة الأونر داخل معاملة وتدقيق ذري. لا تفعيل/حذف أو حسابات موظفين أو نشر؛ مراجعة مستقلة واختبارات MariaDB ما زالت مطلوبة.

- 2026-10-03 UI4 محلي: أيقونات SVG مشتركة للأقسام، قائمة مصغرة قابلة للتوسعة، ترحيب باسم Owner، جرس إشعارات بلا علامة وهمية، لغة واحدة تحفظ الصفحة، ملخص عمليات وروابط أقسام وتفاصيل مطوية. حركة خفيفة مع reduced-motion، ونسختا AR/EN. لا تغييرات مصادقة/قاعدة/حساب أو نشر؛ العدادات غير متاحة إلى حين ربط الوحدات.

- 2026-10-03 UPGRADE-MODE مرشح: دعم0711 أو0750/nobody للنسخ المنشورة فقط بعد واقعة الاستضافة؛ لا تغيير صلاحيات النسخة الحية ولا بيانات/بريد/مفتاح SSH. اختبارات حقيقية للمجموعة والصلاحيات والرفض قبل استهلاك inbox؛ CI runner فقط يجهز مجموعة nobody. ينتظر Linux CI وClaude قبل مولد مصحح.

- 2026-10-03 LIVE1-UPGRADE مرشح: أضيف مسار trusted cPanel لتحديث current الموجود بحفظ release السابق وshared.env؛ checks للreceipt/handler/runtime links/Composer ورفض residue/نفس المصدر والتبديل الذري. لا DB/mail/account/SSH mutation. الحزمةbf7ec51 وصلت inbox غير مفعلة؛ الكود يحتاج Claude وLinux CI قبل استخدامه.

- 2026-10-03 LIVE1-READY: إزالة قفلي bootstrap وعامل البريد المؤقتين فقط، مع إبقاء TTY والتأكيد وقاعدة التجربة والحساب الأول pending والبريد/TOTP والجلسات كما هي. أضيف إثبات حدود العامل ورفض log دون تغيير outbox وتسليم challenge عبر حد SMTP والـPTY. محلياً839 اختباراً/367 ناجحة/472 متخطاة/1766 تحققاً؛ MariaDB/Linux ومراجعة Claude مطلوبان. DB1 أنشأ المالك الجداول13 وhealth200؛ لا تحديث release أو إعداد SMTP أو حساب حي بعد.

- 2026-10-03 UI3: إغلاق عطل روابط صفحات runtime الذي كشفه Claude وCI بنقلها إلى بيانات المتحكم قبل عرض child sections. قبول المراجعة وفحوص الكود الثمانية على ad3b0df؛ PR31 مفتوح دون دمج أو نشر.

- 2026-10-03: UI3 منفذة محلياً: توحيد لوحة Owner والمعاينة، صفحات تنقل مقيدة لـ13 مساحة بلا ربط بيانات، تحديد الصفحة الحالية وحفظها عند تغيير اللغة، روابط الأقسام والإشعارات، حالات تحميل/فشل/منع في المعاينة المحلية فقط، والموبايل يحافظ على الهامبرغر. لا وظائف حفظ/تصدير أو أرقام وهمية، لا فتح بوابات الدخول أو حساب حي أو نشر. مراجعة Claude للكود وCI قيد الانتظار.

- 2026-10-03: ACT1 da4f81b مقبول من Claude وفحوصه الثمانية ناجحة. فحوص ACME/manifest/Composer قبل consume/env/extract، handler داخل القفل، cached candidate يفحص مبكراً؛ نسخ ACME بمجلد sibling ثم rename، ورفض residue دون حذف. التعافي بعزل مسار unpublished محدد بعد مراجعة الحالة، مع حفظ pairs/env/key/ACME. لا تنفيذ حي أو DB/SMTP/readiness، PR30 ينتظر الرأس النهائي.

- 2026-10-03: ACT1 مرشحة لأمرين cPanel مولدين من المصدر العام المراجع: park-old لحفظ الحزمة القديمة، وinstall للتحقق من manifest/الأرشيف والنسخة والمجلدات/handler/env ثم first current. لا CLI على SSH أو توسعة مفتاح، ولا DB/مهاجرات/SMTP/حساب/فتح readiness. إعداد خاص جديد فقط عند غيابه، مفتاح server-only لا يطبع؛ رفض إعداد موجود غير صالح بدلاً من استبداله. CI ومراجعة Claude قبل الاستخدام.

- 2026-10-03: اكتمل دمج PR28 للدخول الحقيقي وPR29 للترجمات، main838a متحقق وحزمته جاهزة محلياً ببصمة مطابقة. ACT1 تخطيط trusted-terminal دون توسعة SSH؛ D-235 يسجل موافقة مسار التجربة/حفظ القديم/SSL والرجوع، ولا نشر أو حساب حي بعد.

- 2026-10-03: تصحيح حزمة الترجمات D4-LANG مقبول6e41b96 بعد مراجعة Claude وCI/bundle Linux؛ PR29 ينتظر رأس التوثيق. لا تغيير بروتوكول SSH أو نشر أو حالة حساب.

- 2026-10-03: D4-LANG مرشحة تضيف lang لجذور البناء والاستخراج مع إثبات AR/EN ورفض أسرار متداخلة، ولا توسع بوابة SSH أو تفعل التطبيق/الحساب. AUTH8b-3 مدموجة PR28 على main0d86973.

- 2026-10-03: AUTH8b-3 مقبولة من Claude على a6c7b26، إصلاحات I1–I4 مكتملة وفحوص MariaDB/CI ناجحة. ربط فعلي لا معاينة شكلية؛ الحساب الحي والنشر لم ينفذا. PR28 ينتظر فحوص رأس التوثيق قبل الدمج.

- 2026-10-03: AUTH8b-3 أصلحت حفظ جلسة Owner عند الرجوع لكل مسارات /login، ورفض /owner قبل TOTP دون مسح proof المعلقة، ورسالة إلغاء جلسة أخرى منتهية. أضافت اختبارات HTTPS staging الإيجابية وHTTP recovery/cap-choice والتفعيل ثم الدخول العادي، دون تجاوز المصادقة أو فتح أعلام النشر. المراجعة النهائية وCI للرأس المصحح مطلوبان قبل الدمج.

- 2026-10-02: AUTH8b-3 مرشحة: ربط HTTP للتفعيل والدخول/TOTP ورمز الاسترداد أحادي الاستخدام واختيار الجلسة، لوحة Owner محمية مع الهوية الحقيقية وإدارة الجلسات والخروج وحالة الخمول. بوابة staging صارمة مسجلة فقط وغير مفعلة، وcookies مشفرة لتعريف الجهاز وتذكر الرمز فقط. لا أرقام أقسام وهمية أو معاينة عامة أو حساب حي أو نشر؛ تنتظر CI/MariaDB ومراجعة Claude.

- 2026-10-02: AUTH8b-2 الكود 5866bcd مقبول من Claude بعد إغلاق B1/I1–I5؛ فحوص push/PR الثمانية ناجحة وMariaDB394/5758 قبل وبعد reset بلا skip. PR27 ينتظر رأس التوثيق والدمج. خدمات فقط، لا HTTP أو حساب حي أو نشر. المرشح التالي تاريخي.

- 2026-10-02: AUTH8b-2 مرشحة في PR27: خدمات دخول Owner بكلمة المرور/TOTP وجلسات server-side وحد الجهازين والاختيار، مع تدقيق نجاح الدخول وبداية القفل وإلغاء الجلسة. أصلح فشل التنافس المكتشف في MariaDB باستخدام current locking reads، وأضاف assertions لتدقيق القفل أثناء التفعيل ورفض أهداف اختيار غير فعالة. لا HTTP أو نشر؛ ليست مقبولة قبل CI ومراجعة الرأس المصحح.

- 2026-10-02: AUTH8b-1 مقبولة ككود 0d83447 بعد مراجعة Claude بلا مانع وMariaDB push/PR 321/4952 قبل وبعد reset بلا skip. PR #26 ينتظر فحوص الرأس التوثيقي النهائي ثم الدمج. تفعيل ذري فقط، لا HTTP أو دخول كامل أو حساب حي أو نشر. المرشح التالي تاريخي.

- 2026-10-02: AUTH8b-1 مرشحة: خدمة تفعيل First Owner تحت قفل المستخدم ثم TOTP، تحقق proof بعد القفل، وكتابة users.status/history/audit في معاملة واحدة ثم إبطال proof. اختبارات رفض المتطلبات والقفل والمهلة والتخزين المتعثر والتنافس؛ مراجعة Claude وMariaDB قبل القبول. لا HTTP أو جلسة أو حساب حي أو نشر.

- 2026-10-02: AUTH8b-0 مقبولة ككود ba6bdf2 بعد إغلاق Claude ملاحظات FK/types/newline ونجاح MariaDB الحقيقي 294/4585 قبل وبعد reset و43/257 للإعادة المنفردة. PR #25 ينتظر فحوص الرأس التوثيقي والدمج؛ المخططان فقط، لا تفعيل أو دخول أو نشر. أوصاف المرشحات التالية تاريخية.

- 2026-10-02: AUTH8b-0 مرشح مخطط فقط: audit_events وتاريخ user_status_changes مع مراجع مقيدة وأوقات دقيقة وقيود JSON/أزواج/حالات، وتراجع يرفض البيانات الموجودة. اختباران على MariaDB المعزولة وتعديل العد التراكمي لـCI بمقدار جدولين. لا تفعيل حساب أو خدمة أو جلسة مخولة أو نشر؛ مراجعة Claude وCI الفعلي قبل القبول.

- 2026-10-02: AUTH8a مقبولة على c834948 بعد مراجعة Claude وMariaDB الفعلي؛ مخطط الجلسات واختباراته فقط. PR #24 ينتظر فحوص الرأس التوثيقي والدمج. AUTH8b مخططة وتحتاج سجل التدقيق وتاريخ حالة المستخدم؛ قرارات مهلة الدخول/نطاق التدقيق/تعريف الجهاز معتمدة D-231/D-232/D-233، ولم يبدأ كودها. لا حساب حي أو SMTP أو نشر. المرشح التالي تاريخي.

- 2026-10-02: AUTH8a مرشحة على 6069775 وPR #24: مخطط user_sessions ببصمات وتاريخ جلسات وقيود أوقات وإبطال ومراجع مقيدة، rollback يرفض بيانات محفوظة، وفحوص CI إعادة إنشاء مستقلة. لا خدمة جلسات أو دخول active أو حساب حي أو نشر؛ AUTH8b للربط بعد القبول.

- 2026-10-02: AUTH7 مقبولة بعد مراجعة Claude وفحوص e880cc9؛ ربط HTTP المقيد لتغيير كلمة المرور والتحقق من البريد وإعداد TOTP/تأكيده/استرداده، دون دخول active. اختبار تبادل session ملفات/cookies وقراءة GET بلا DB writes؛ إصلاح مساعد الاختبار فقط لإعادة ربط redirect store. استقبال fragment عند تحميل الصفحة وتغيره بنفس الصفحة، بلا network/storage. PR #23 ينتظر آخر head توثيقي أخضر قبل الدمج. SMTP/bootstrap والنشر باقية مقفلة؛ البنود السابقة مرشحات تاريخية.

- AUTH7: طبقة HTTP محلية مقفلة افتراضياً للتفعيل المقيد، نماذج POST مع CSRF ورسائل AR/EN، ردود مباشرة no-store للمفتاح/رموز الاسترداد، استقبال token عبر fragment ثم POST، لا حفظ أسرار في session/flash ولا QR خارجي. كود مرشح للمراجعة وMariaDB، لا جلسة active أو SMTP حي أو نشر أو فتح bootstrap. AUTH6b مقبولة ومندمجة #22.

- 2026-10-01: AUTH6b مرشحة: خدمة إعداد TOTP وتأكيده وإصدار/استبدال عشرة رموز مجزأة وتأكيد حفظ نسخة محددة. تشفير Laravel ومكتبة Google2FA 9.1.0، منع replay وقفل D-229/D-230 واختبارات RFC/MariaDB؛ مراجعة Claude وCI قيد التحقق. لا HTTP أو حساب active أو نشر أو فتح bootstrap.

- 2026-10-01: S-02-UI2 تبسط قائمة الموبايل: هامبرغر مع تسمية واضحة، قائمة عمودية مغلقة افتراضياً تحت الشريط، بلا تغطية المحتوى أو ازدحام sidebar. تحسين JS محلي للإغلاق والتركيز دون تخزين أو شبكة؛ لا تغيير صلاحيات أو نشر. قبول Claude/CI منفصلان عن نجاح الفحص المحلي.

- 2026-10-01: S-02-UI1 أضافت معاينة محلية لـOwner وفق WF-09 بالعربية/الإنكليزية، وملخص الأقسام/المال المفصول والتنبيهات والحركة والتقارير بحالات صريحة دون بيانات وهمية. Skeleton/failure/denied أمثلة بصرية؛ لا DB/Auth أو جلسة/POST/تصدير أو نشر. guard مشترك مع UI0، وتنقل موبايل مطوي. تخطيط Claude مكتمل، مراجعة الكود وCI قبل القبول.

- 2026-10-01: أغلقت AUTH6a على 302cf7a ككود ومراجعة وCI: جدولان للوسائل الأمنية وقيودهما، رفض rollback عند بيانات موجودة، اختبارات MariaDB فعلياً 174/3341 بلا skip و16/105 منعزل، ومراجعة Claude بلا مانع. خدمة TOTP وreplay وإصدار الرموز والدخول ليست منفذة بهذه الشريحة؛ AUTH6b تليها وفق D-229/D-230.

- 2026-10-01: بدأ AUTH6a بعد خطة Claude واعتماد D-229/D-230: migrations 000009/000010 لمخطط TOTP ورموز الاسترداد، TotpSchemaTest لقيود الحالة والمراجع والتفرد والتاريخ، وبوابة rollback منعزل مع إعادة الإنشاء؛ لا خدمة تحقق أو مكتبة OTP أو HTTP أو حساب active أو نشر. الفحص الحقيقي والمراجعة قبل القبول. AUTH5 مدموجة في #18 على main@9cebd14 وفحوص main ناجحة؛ قفل البريد الحي باقٍ.

- 2026-10-01: S-02-GIT1 دمجت كل السلسلة المراجعة والفرعين الجانبيين وحذفت 17 remote refs مثبتة الدمج؛ main متحقق عند 9a3d0b2. S-02-AUTH5 قيد التنفيذ بعامل تحقق بريد محدود وأمر حي مقفل؛ مهلة من بدء الإرسال وفق D-228. لا HTTP أو إرسال خارجي أو TOTP أو نشر؛ قبول الكود ينتظر مراجعة Claude وMariaDB.

- 2026-10-01: S-02-AUTH4 مكتملة ككود ومراجعة وCI على 21b9370 وPR مسودة #16: طلب تحدي بريد أول Owner وحدث outbox ذري بلا أسرار، حدود D-227، استهلاك أحادي الاستخدام على صفوف مقفلة وتجديد proof دون تمديد. أضيفت migrations واختبارات الحدود والتنافس والتراجع، وأغلق Claude الملاحظات الثلاث؛ لا إرسال فعلي أو HTTP أو تفعيل أو نشر.

## 2026-10-01 — S-02-AUTH3 كود ومراجعة وCI

- خدمة جلسة تفعيل أول Owner مقيدة 900 ثانية بلا login أو active: stamp خادمي مرتبط بالجلسة وحالة الأمان، تجديد ID وCSRF وإبطال proof عند تغير الحالة أو انتهاء الوقت. تغيير الكلمة يحفظ المهلة الأصلية؛ إعادة الدخول بالكلمة الجديدة تستأنف التقدم.
- إعادة استخدام أهلية AUTH2، وguard اختياري قبل CAS في AUTH1 بعد HIBP لمنع الحفظ بجلسة منتهية. PR #15 مسودة؛ لا HTTP أو بريد/TOTP أو فتح bootstrap أو حسابات حية أو دمج/نشر.
- اكتملت مراجعة Claude وCI/MariaDB push/PR على 5d9edf1 بعد تصحيح قراءة account_code وتقوية اختبارات انتهاء الجلسة قبل/بعد الحفظ وعدم وجود queries للرفض المبكر. البوابات التالية موثقة في مرجع AUTH3؛ لا دخول فعلي حتى اكتمالها.

## 2026-10-01 — S-02-AUTH2

- إضافة FirstOwnerCredentials::verify لأول Owner في pending_first_login: تحقق الكلمة المؤقتة الصالحة أو الدائمة بعد AUTH1، وعداد فشل وقفل 15 دقيقة عند الخامسة وفق D-226. إعادة فحص الأهلية والبصمة تحت قفل MariaDB؛ النجاح يعيد معرفاً فقط ويصفر المحاولات، وليس جلسة أو تفعيل حساب.
- رسائل رفض عامة عربية/إنكليزية، حماية معامل الكلمة، وفحص dummy Argon2id للهوية غير المؤهلة؛ لا HIBP عند الدخول. اختبارات MariaDB للحالات والسباقات والأسرار وعمليتين محجوبتين فعلياً على القفل؛ أضيفت لفلتر CI قبل التراجع وبعد إعادة الإنشاء.
- PR #14 مسودة فوق AUTH1؛ لا schema جديد أو bootstrap unlock أو حساب حي أو HTTP أو دمج أو نشر. تفاصيل المراجعة والتحقق في CLAUDE_S02_AUTH2_REVIEW.md وسجل التحقق.

- 2026-10-01: اكتملت S-02-AUTH1 ككود ومراجعة وCI على `b14c4bd`: خدمة استبدال الكلمة المؤقتة لأول Owner مرة واحدة عبر UPDATE مشروط بالبصمة والحالة وصلاحية MariaDB والقفل والدور والحارس؛ سياسة AUTH0 خارج transaction، ورسائل AR/EN بلا كلمة خام في validation exception. أغلق Claude I-1 باختبار trace فعلي وعزل fixture؛ CI وMariaDB push/PR ناجحة، PR #13 Draft. يبقى الحساب pending بلا جلسة حتى البريد/TOTP؛ لا حساب حي أو دخول أو دمج/نشر.

- 2026-09-30: اكتملت S-02-AUTH0 ككود ومراجعة وCI على `15af318`: Argon2id بلا قطع كلمات UTF-8، وقاعدة الكلمة الدائمة 15 حرفاً/دعم مسافات بلا تركيب مصطنع؛ HIBP range prefix-only عند تعيين جديد، مع fail-closed ورسالة آمنة مترجمة عند التعذر وفق D-225. اعتمد Claude الكود والتحسين؛ CI وMariaDB push/PR ناجحة، وPR #12 Draft؛ لا تغيير كلمات قائمة أو حسابات حية أو فتح bootstrap أو دخول/نشر/دمج.

- 2026-09-30: S-02-ID4 أضافت حارس أول Owner والخدمة وCLI تفاعلي موثوق، بكلمة عشوائية مجزأة/24 ساعة وpending_first_login بلا قسم أو جلسة. أغلق Claude F1/F2 على `5836f2c`؛ MariaDB وCI push/PR ناجحة. الأمر مقفل كودياً حتى جاهزية المصادقة بالمراجعة؛ PR #11 Draft بلا حسابات حية أو Auth/UI أو نشر/دمج.

- 2026-09-30: S-02-ID3 هيأت عدادات `CR`/`HR`/`OWN` بقيمة 1 وأضافت حجز الرمز بمعاملة مستقلة وقفل صف. قُوي اختبار التزامن ورفض التراجع بعد الحجز عقب مراجعة Claude؛ MariaDB وCI push/PR خضراء وأغلق Claude ملاحظتيه. لا إنشاء حساب أو دخول أو واجهة أو نشر أو دمج.

- 2026-09-30: S-02-UI0 أضافت معاينة محلية محدودة لشاشة الدخول بالعربية والإنكليزية؛ صُغرت البطاقة وخفف حضور الذهبي، واستُخدم المصطلح المعتمد «رمز الموظف» دون Cairo. لا إرسال بيانات أو جلسات أو حسابات؛ رفض GET من مضيف أو عنوان غير محلي. راجع Claude الإصلاحات وأغلق الملاحظات؛ لم تُنشر أو تُدمج.
- 2026-09-30: S-02-ID2 أضافت مخطط `account_code_sequences` المقيد واختبار رفض namespace مع فراغ ختامي، مع rollback/recreate منفصل. MariaDB وCI push/PR خضراء بعد إعادة تشغيل فحص PR الملغى؛ أغلق Claude ملاحظته. لا توليد رمز أو حساب أو دخول أو نشر أو دمج.
- 2026-09-30: S-02-ID1 أضافت مخطط `users` فقط بمراجع الأقسام والأدوار والحسابات السابقة، وباختبارات قيود MariaDB والتراجع وإعادة الإنشاء. أصلحت مراجعة Claude قبول الحالة ذات المسافة اللاحقة وقوّيت اختبار الفهارس؛ MariaDB وCI خضراء. لا حسابات أو مصادقة أو صلاحيات أو Staging أو دمج.
- 2026-09-30: S-02-ID0 أضافت migration مستقلاً وذرياً لكل من `departments` و`roles` مع InnoDB/utf8mb4 وقيود MariaDB واختبار CI للإنشاء والتراجع والإعادة. اجتازت Linux CI ومراجعة Claude بعد إصلاح DDL؛ لا seed أو حسابات أو Staging أو دمج.

- 2026-09-30: استُعيد اتصال SSH عبر البصمة المثبتة ونُقلت حزمة S-01 المعتمدة إلى inbox الخاص عبر بوابة upload-only؛ ردّ الخادم `received-not-activated`. نُقلت شريحة D3f المحلية إلى فرع مستقل للاختبار وCI؛ لا تفعيل أو DB أو تغيير في public أو Production.
- 2026-09-29: بدء D3e للتحقق من SHA للحزمة الواردة ونسخها قبل فحص ZIP بمجلد خاص؛ كود محلي غير منشور، لا تفعيل أو قاعدة أو تغيير عام. مرجع S01_D3E_REVIEW.md.
- 2026-09-29: تثبيت gate D3d المقيّد من source a28207f بموافقة المالك وبصمة متحققة؛ لا تغيير authorized_keys أو نقل مفتاح خاص. probe مباشر جاهز، لكن SSH الخارجي يفشل قبل المصادقة؛ لا نقل حزمة أو تفعيل تطبيق أو تغيير DB/Production/Merge. مرجع S01_D3D_REVIEW.md.
- 2026-09-29: D3d أضاف بوابة SSH upload-only بقفل ثابت واستعادة partial آمنة، وترقية موثوقة ببصمة gate قديمة وbackup دون تغيير authorized_keys. مراجعة مستقلة ومحلي ناجح؛ Linux والتثبيت الحي pending، لا نشر أو Merge.
- 2026-09-29: S-01-D2: مولد أمر تثبيت بوابة SSH ومفتاح مقيّد، مع حفظ المفاتيح الأخرى ونسخة إعداد والتكرار الآمن وكتابة ذرية للإذن وfsync ورفض التعارضات والروابط؛ مراجعة Claude وإعادة مراجعة بلا مانع كود، بانتظار Linux CI قبل تسليم الأمر؛ لا تفعيل حي أو نشر تطبيق.
- 2026-09-29: إضافة S-01-D1 بوابة CLI لفحص SSH فقط واختبارات رفض الأوامر خارج allowlist؛ لا installer أو نشر أو تغيير استضافة بهذه الدفعة.
- 2026-09-27: تسوية مراجعة Claude للأساس المدموج من `S-01`: فصل `/up` عن جلسات الويب، تسجيل فشله داخلياً بلا تسريب، إصلاح افتراضيات checkout النظيف، تقوية اختبارات الصحة وسياسة الملفات وCI، وتحديث وثائق الحالة ومرجع المراجعة؛ فُتح PR رقم 2 ونجح CI، وتبقى إعادة مراجعة مستهدفة قبل الدمج وStaging.
- 2026-09-27: إصلاح CI على Linux بإزالة مجموعة اختبارات Unit الفارغة من `phpunit.xml` بعد حذف الاختبار الوهمي، بدلاً من تتبع مجلد فارغ أو إضافة ملف لا يختبر شيئاً.
- 2026-09-27: نجاح أول CI فعلي على GitHub للـcommit `169cc5f`: فحص الأسرار وبوابة PHP 8.4 ناجحان؛ لا نشر ضمن هذا المسار.
- 2026-09-27: إضافة CI قراءة فقط لـPHP 8.4 يشمل Composer وPint والاختبارات والتدقيق الأمني وGitleaks؛ لم يُرفع أو يُشغّل على GitHub بعد.
- 2026-09-27: بدء `S-01` وتأسيس Laravel `13.33.0` على PHP target `8.4.25`، مع صفحة تحقق عربية/إنكليزية ومسار صحة آمن، من دون مصادقة أو جداول مجال أو Staging.
- 2026-09-18: اعتماد D-168 لإغلاق تحسينات الفيزا: حد المرفقات الفعالة، فحص البصمات الأسبوعي، استبعاد فئة الخدمة، وقياس فواصل البريد.
- 2026-09-18: اعتماد D-167 لنطاق مفاتيح منع التكرار لكل أمر فيزا حساس وبصمة الحمولة وإعادة النتيجة السابقة.
- 2026-09-18: اعتماد D-166 لمعرف طلب الفيزا العام الدائم `VIS-000001` وتوحيده في الواجهة والإشعارات والتقارير.
- 2026-09-18: اعتماد D-165 لإشعار كل رؤساء قسم الفيزا بطلب التعديل أو إعادة التقديم مع منع التكرار وتداخل القرار.
- 2026-09-18: اعتماد D-164 لتعميم سياسة محاولات وإعادة إرسال المالية على الطلب والتعديل والتصحيح الإداري والإبطال.
- 2026-09-18: اعتماد D-163 لبوابة فحص مرفقات الفيزا مع مؤشر مرئي وحفظ الطلب ومنع المراجعة والمالية حتى الجاهزية.
- 2026-09-18: اعتماد D-162 لنطاق حقول مراجعات الفيزا والربح المشتق غير القابل للتحرير.
- 2026-09-18: اعتماد D-161 كمانع إطلاق لاختبار رفع عشرة ملفات بحجم 10MB فعلياً على نطاق CRM بعد ضبط حدود PHP الخاصة به.
- 2026-09-18: اعتماد D-160 للسماح بتصحيح رمز العملة مع بقاء المبالغ، من دون تحويل أو سعر صرف، وإظهار المقارنة للمالية.
- 2026-09-18: اعتماد D-159 لعلم خدمة فيزا صريح يظهر حقول مسار النقل ويحفظ لقطته بدلاً من تحليل اسم الخدمة.
- 2026-09-18: اعتماد D-158 لفصل إبطال الفيزا وإشعار `void` عن الأرشفة التنظيمية، وحسم مصير المراجعة النشطة.
- 2026-09-18: اعتماد D-157 لصلاحيات إرجاع طلب الفيزا وإعادة تقديمه ومنع التعديل المباشر، مع إشعار مالية مميز يقارن قبل وبعد.
- 2026-09-18: اعتماد D-156 لتتبع كل مستلم مالي منفرداً وإعادة الإرسال للفاشلين فقط حتى لا تضيع رسالة أو تتكرر على الناجحين.
- 2026-09-18: اعتماد D-155 لمصفوفة انتقال حالات الفيزا الصريحة ومنع تغيير الحالة المباشر أو تسجيل الحالة نفسها كانتقال.
- 2026-09-18: اعتماد D-154 لجدول حارس مراجعة الفيزا النشطة المتوافق مع MariaDB 10.11 وإغلاق آخر ملاحظة مانعة من T-006.
- 2026-09-18: اعتماد D-153 لمنع تزامن جولة تصحيح وطلب تعديل على طلب الفيزا نفسه مع إبقاء بقية الطلبات متاحة بالتوازي.
- 2026-09-18: اعتماد D-152 لقفل نسخة الفيزا عند اعتماد التعديل مع زر إعادة إرسال المالية ومسار تصحيح يستبدل الإشعار القديم المتعثر.
- 2026-09-18: اعتماد D-151 لاستبعاد ميزة أرشيف ما بعد إصدار الفيزا القديمة من CRM وإغلاق أول ملاحظة مانعة في T-006.
- 2026-09-18: إكمال Claude لمراجعة T-006 القراءة فقط لنموذج الفيزا، وتسجيل 4 ملاحظات مانعة و9 مهمة وتسليمها لمراجعة Codex والمالك.
- 2026-09-18: اعتماد D-150 لاستبعاد حالتي الفيزا الميتتين وحصر الحالات الفعلية وإغلاق نموذج بيانات الفيزا تخطيطياً.
- 2026-09-18: اعتماد D-149 لدليل خدمات الفيزا المنظم ومنع تكرار الدول والأنواع والخدمات والموردين بقيود قاعدة البيانات.
- 2026-09-18: اعتماد D-148 لفهارس الفيزا الموجهة للاستعلامات الفعلية ومنع الفهرسة العشوائية.
- 2026-09-18: اعتماد D-147 لمرفقات الفيزا الخاصة وفحصها وحجرها وإزالتها المنطقية وربط إشعار المالية بلقطة المرفقات المرسلة.
- 2026-09-17: اعتماد D-146 لثلاث محاولات إرسال مالي آلية وفشل يحتاج تدخلاً وإعادة يدوية آمنة للسجل نفسه.
- 2026-09-17: اعتماد D-145 لسجل الإشعار المالي ومحاولاته، وإعادة إرسال النسخة نفسها بعنوان صريح من دون إنشاء طلب جديد.
- 2026-09-17: اعتماد D-144 لنطاق التصحيح الإداري الكامل لحقول الفيزا التشغيلية مع حماية هوية الطلب وملكيته وتاريخه.
- 2026-09-17: اعتماد D-143 لنسخ طلب تعديل الفيزا وقفل النسخة بعد المالية والتصحيح الإداري بإشعار خاص مرتبط بالإرسال السابق.
- 2026-09-17: اعتماد D-142 لجولة تصحيح طلب الفيزا الجديد وحقولها المنظمة ومنع أكثر من جولة فعالة وحفظ تاريخ الجولات.
- 2026-09-17: اعتماد D-141 للحالة الحالية لطلب الفيزا وسجل انتقالاتها وآلة الحالات وفصل مراجعة التصحيح عن نتيجة الفيزا.
- 2026-09-17: اعتماد D-140 للتحقق الدلالي الموحد لكل الحقول، ودقة المال، وتطبيع رقم الجواز وتنبيهه بين الطلبات من دون منع مشروع.
- 2026-09-17: اعتماد D-139 لنموذج طلب الفيزا ومسافريه، مع رقم جواز فقط لكل مسافر ونسخة مقترحة لأي تغيير لاحق.
- 2026-09-17: اعتماد D-138 لإعداد تذكير عدم تسجيل الدوام المؤرخ لكل موظف وتعطيله المؤقت ومنع تكرار التنبيه.
- 2026-09-17: اعتماد D-137 للعطل الرسمية واستثناءات الدوام الطارئة ونطاقاتها وإلغائها المدقق دون حذف التاريخ.
- 2026-09-16: اعتماد D-136 لنموذج جلسة الدوام التشغيلية وحالاتها وربط الحركات ومنع التداخل واشتقاق الساعات.
- 2026-09-16: اعتماد D-135 لنموذج حركات الدوام غير القابلة للتعديل وتصحيحات HR المنفصلة والقيمة الفعالة ومنع التكرار.
- 2026-09-16: اعتماد D-134 لسلوك الجهاز الثالث: رفض الجلسة الجديدة حتى يختار المستخدم جلسة نشطة ويبطلها بنفسه.
- 2026-09-16: اعتماد D-133 لنموذج جلسات الدخول الآمن وحد الجهازين والانتهاء والإبطال ورؤية المستخدم لجلساته.
- 2026-09-16: اعتماد D-132 لمنع حذف الأقسام، وضبط تعطيلها وإعادة تفعيلها مع حماية المستخدمين النشطين والسجلات المفتوحة والتاريخ.
- 2026-09-16: اعتماد D-131 للقطات استعادة النماذج المشفرة والمؤقتة من دون إدخال مسودات أعمال في النسخة الأولى.
- 2026-09-16: اعتماد D-130 للمعرفات العامة الفريدة ومفاتيح منع التكرار ومنع حذف أو اختفاء سجلات الأعمال.
- 2026-09-16: اعتماد D-129 لتغيير بريد الاسترداد وتوليد عشرة رموز أحادية تظهر مرة واحدة وتخزن كبصمات ولا يراها الإداريون.
- 2026-09-16: اعتماد D-128 لحالات دورة حياة الحساب وفصل القفل الأمني ومنع حذف الحساب أو إعادة استخدام رمزه.
- 2026-09-16: اعتماد D-127 للاسترداد الذاتي الآمن لكلمة المرور عبر بريد موثق ورموز احتياطية أحادية الاستخدام.
- 2026-09-16: اعتماد D-126 لجدول `users` موحد وفصل بيانات المجال، وإضافة بوابة مراجعة Claude الإلزامية لحزمة نموذج البيانات قبل إغلاقها.
- 2026-09-16: اعتماد D-125 لعدة رؤساء نشطين للقسم نفسه مع نسبة كل إجراء للحساب المنفذ ومنع هوية رئيس مشتركة.
- 2026-09-16: اعتماد D-124 لدور نشط واحد لكل حساب وتاريخ تغييرات الدور وإبطال الجلسات، مع منع تكديس الأدوار.
- 2026-09-16: بدء تصميم نموذج البيانات واعتماد D-123 للقسم الحالي وتاريخ انتقال الموظف وثبات قسم السجلات التاريخية.
- 2026-09-15: اعتماد D-122 لتقارير الدوام اليومية والشهرية ونطاق رؤيتها، وإغلاق مواصفة الدوام وظيفياً بانتظار نموذج البيانات والاختبارات.
- 2026-09-15: اعتماد D-121 لتخصيص وقت تذكير عدم التسجيل لكل موظف بدلاً من وقت موحد، مع التعديل أو التعطيل من HR.
- 2026-09-15: اعتماد D-120 لمطلوب ثماني ساعات أساسية يومياً من مجموع الجلسات، مع إظهار النقص وفصل الإضافي وعدم منع الخروج.
- 2026-09-15: اعتماد D-119 لمنع تداخل جلسات الدوام في الحفظ والتصحيح بلا تجاوز، وتسجيل مسألة اعتماد معنى مدة الثماني ساعات.
- 2026-09-15: اعتماد D-118 لبدء الدوام بأي وقت وجعل 06:00 حد يوم تقارير فقط، مع إبقاء الجلسة العابرة على يوم بدئها.
- 2026-09-15: اعتماد D-117 لبدء الإضافي مباشرة بلا موافقة مسبقة، مع الرؤية الإدارية ومنع تفسيره كاستحقاق مالي تلقائي.
- 2026-09-15: اعتماد D-116 لعدة جلسات إضافية غير متداخلة في يوم الدوام نفسه، مع حفظ التفاصيل وتجميع الإضافي منفصلاً.
- 2026-09-15: إنشاء مواصفة الدوام المستقلة واعتماد D-115 لبدء وإنهاء الإضافي يدوياً بعد إغلاق الأساسي، مع منع التداخل والتكرار.
- 2026-09-15: اعتماد D-114 وإضافة WF-11 للتصدير وWF-12 لاطلاع Owner على المحادثات، وتصحيح ملاحظات Wireframes المباشرة من T-005.
- 2026-09-15: اعتماد D-113 وتوحيد ترجمة حالة الفيزا `submitted` إلى «تم التقديم»، وفصلها لغوياً عن إرسال البريد والإشعارات.
- 2026-09-15: اعتماد D-112 للوحة Owner كاملة ثابتة في v1 وتأجيل تخصيص التخطيط والعروض المحفوظة فقط، مع تحديث المتطلبات والموجز والـWireframes والبوابة.
- 2026-09-15: اعتماد D-111 لاستبعاد البحث العام الشامل من v1 والإبقاء على بحث محلي داخل القوائم مع عزل خادمي واختبارات منع التسريب.
- 2026-09-15: اعتماد D-110 لإبقاء الإجازات ورقية عند الإطلاق وتعطيل وحدة الإجازات مركزياً في الخادم والواجهة حتى تفعيل إداري لاحق، وتحديث Wireframes الإطلاق وفق ذلك.
- 2026-09-15: اعتماد D-109 لطبقة الواجهة Laravel Blade + Alpine.js + Tabler المجاني، بلا SPA أو Node build على خادم cPanel، وإغلاق السؤال الأول من مراجعة T-005.
- 2026-09-15: حفظ تسليم Claude T-005 ومراجعته الأولية بواسطة Codex؛ سُجلت الموانع وملاحظات Tabler والاعتراض على تخصيصات v1 من دون اعتمادها أو تغيير القرارات تلقائياً.
- 2026-09-15: اعتماد D-108 وإغلاق Wireframes وظيفياً، وإنشاء برومبت T-005 وتسجيل مراجعة Claude قراءة فقط لكل التخطيط بعد T-004 واتجاه Tabler.
- 2026-09-15: اعتماد D-107 لتفصيل إجراءات واجهة HR وإظهار الملخص المالي للـOwner داخل كل قسم مع فصل العملات والمقارنة وفتح التفاصيل المفلترة.
- 2026-09-15: إضافة Wireframes لوحة HR وتقويم استثناء الدوام ولوحة الـOwner وتخصيصها والمناسبة الموسمية، مع خمسة أسئلة اعتماد نهائية قبل إغلاق محور UX وإحالته إلى Claude.
- 2026-09-15: اعتماد دفعة رؤساء الأقسام في D-106، وتفصيل ترتيب طابور تعديل الفيزا ودورة الرفض للتصحيح وإعادة التقديم، واعتماد موضع أفعال إنشاء الحجوزات.
- 2026-09-15: اعتماد دفعة Wireframes الموظف في D-105، وفصل إنشاء طلب الفيزا الجديد عن تقديم طلب التعديل، وإضافة مخططي رئيس قسم الفيزا ورئيس قسم الحجوزات للمراجعة.
- 2026-09-15: تصحيح Wireframes المحادثة لتظهر للطرفين: الموظف يبدأ التواصل المباشر مع رئيس قسمه الحالي، والرئيس يتواصل مع موظفي قسمه؛ وتثبيت بقاء بطاقة الدوام في الصفحة الرئيسية للموظف.
- 2026-09-15: اعتماد موجز UX وظيفياً في D-104 وإنشاء الدفعة الأولى من `UX_WIREFRAMES.md` لتسجيل الدخول وصفحة الموظف المتجاوبة والإشعارات ومحادثة الزاوية؛ لا يوجد كود تطبيق أو اعتماد نهائي لـTabler.
- 2026-09-15: إنشاء `docs/01-planning/UX_DESIGN_BRIEF.md` كمسودة تجمع اتجاه الواجهة وتجربة الأدوار والتنقل والإشعارات والمحادثة والحالات المتجاوبة والمناسبات ومعايير القبول؛ تنتظر اعتماد صاحب المشروع ولا تمثل بدء تنفيذ.
- 2026-09-15: إضافة D-103 بحالة `مقترح للمراجعة` لتوثيق اتجاه الواجهة الرسمي الحديث وترشيح Tabler كأساس بصري فقط، مع التنقل المتجاوب والإشعارات ومحادثة الزاوية والحركة الخفيفة والمناسبات الموسمية؛ لم يُعتمد القالب نهائياً ولم يبدأ أي تنفيذ.
- 2026-09-13: إضافة `docs/04-presentations/CAESAR_CRM_EXECUTIVE_STUDY.html` كدراسة تنفيذية عربية ذاتية الاحتواء للإدارة، تشمل الهدف والنطاق والتدفقات والصلاحيات وتجربة الاستخدام والأمان والتقنيات والاستضافة والنسخ والنقل وخارطة الطريق، من دون تحويل المقترحات أو الأعمال المستقبلية إلى منجزات.
- 2026-09-13: تحسين كثافة الدراسة التنفيذية بتصغير الخطوط والمسافات، وإضافة مخطط تدفق مرئي للمستويات الثلاثة، وحذف خاتمة بوابة بدء البرمجة بناءً على طلب صاحب المشروع.

## 2026-09-13

### أضيف

- إضافة `RESERVATIONS_WORKFLOW_SPEC.md` كمواصفة مصدرية شاملة لتذاكر الطيران والنقل البري: الحقول، أنواع العمليات، الحسابات، المالية، التصحيح، التذكيرات، الصلاحيات، التقارير، مشاكل المصدر، التحقق والقرارات المفتوحة.
- اعتماد D-072 لإبقاء حالة الدفع ونوع العميل منفصلين كما في التدفق الحالي، مع نقدي أو حساب آجل وثلاثة مواقع للكاش.
- اعتماد D-073 لإبقاء اسم المسافر حقلاً واحداً، مع بيان مالي وإيميل يوضحان أعداد الفئات وأسعار الفرد وإجمالياتها عند توفر التفصيل من دون اختلاق قيم غير مدخلة.
- اعتماد D-074 لإبقاء الإصدار والتعديل والتقسيم والاسترداد سجلات مستقلة، مع استخدام `PNR` للبحث لا كعلاقة أصل إلزامية.
- اعتماد D-075 لتسجيل تاريخ ووقت رحلة الطيران معاً بتوقيت دمشق، ومنع تحويل الرحلة بصمت إلى منتصف الليل.
- اعتماد D-076 لإضافة `JOD` إلى الحجوزات والنقل وتثبيتها مع الفيزا، مع بقاء التقارير مفصولة حسب العملة.
- اعتماد D-077 لتصحيح رئيس قسم الحجوزات تذاكر الطيران والنقل البري وإعادة إرسال إشعار المالية المتعثر لكليهما، مع التدقيق ومنع التكرار.
- إغلاق الأسئلة الوظيفية المفتوحة في مواصفة الحجوزات واعتمادها خط أساس، والانتقال إلى الفحص التفصيلي للدوام.

### عُدّل

- تصحيح متطلبات اختبار حمل الدوام لإزالة نقاط المتابعة الدورية الملغاة مسبقاً وفق D-056، والإبقاء على حركات الحضور والانصراف والإضافي والإجازات فقط.
- اعتماد D-078 لاحتساب ساعات الدوام الفعلية والأساسي والإضافي فقط، وتأجيل جداول المناوبات والتأخير والخروج المبكر إلى ما بعد النسخة الأولى.
- اعتماد D-079 للسماح بعدة جلسات دخول وخروج غير متداخلة في يوم الدوام نفسه وجمع مددها، مع فصل الأساسي والإضافي ومنع التكرار.
- اعتماد D-080 لتصحيح HR لحركة دوام منسية مع تاريخ كامل وإشعار الموظف ورؤية الـOwner، وتنبيه الموظف عند عدم تسجيل دوام مستحق.
- اعتماد D-081 لتقويم استثناءات الدوام الذي يديره HR للشركة أو قسم أو موظفين، مع اعتبار كل يوم يوم دوام افتراضياً وعدم حذف الساعات الفعلية.
- اعتماد D-082 لتوقيت تنبيه عدم تسجيل الدوام مرة واحدة افتراضياً الساعة 12:00 ظهراً بتوقيت دمشق، مع إعداد مدقق يستطيع HR تغييره ومنع التكرار والاستثناءات المعتمدة.
- اعتماد D-083 لمعالجة جلسة الدوام المغلقة آلياً بعد 24 ساعة دون اعتماد مدتها، وحصر قرار HR في تصحيح وقت الخروج واعتماد الجلسة أو إلغاء احتسابها بسبب.
- اعتماد D-084 لدورة إدارة الحسابات حسب النطاق، بما يشمل الإنشاء والإيقاف وإعادة التفعيل وإعادة تعيين كلمة المرور والتدقيق وإبطال الجلسات وإشعار الـOwner.
- اعتماد D-085 لعزل رؤية الدوام حسب الدور والقسم، مع إبقاء تعديل الحركات حصراً لدى HR.
- اعتماد D-086 لشكل سجل التدقيق ونطاق الرؤية والتصدير، وفصله عن تاريخ السجل المبسط الظاهر للموظف.
- اعتماد D-087 لتوزيع ملكية إعدادات الوحدة وHR والشركة، وتأريخ سريانها وحماية الضوابط الأساسية من التعطيل.
- اعتماد D-088 لحدود منح HR وOwner ومنع رفع الصلاحية وفحصها على الخادم وإبطال الجلسات واختبارات الرفض.
- اعتماد D-089 لتعاميم وتكليفات HR الإدارية ولنطاق إنشاء ورؤية وتعديل الملفات الإدارية حسب الدور والمنشئ.
- اعتماد D-090 لإنذار فشل الإرسال المالي الحرج وإعادة الإرسال الآمنة، وإغلاق مصفوفة الصلاحيات الوظيفية وتثبيت عدم تسجيل دوام للـOwner.
- اعتماد D-091 لأساس لوحة رئيس القسم اليومية ولاستثناء إنشاء رئيس قسم الحجوزات تذكرة طيران أو نقل بري بنفس نموذج الموظف.
- اعتماد D-092 لفصل مؤشرات وقوائم لوحة الحجوزات بين التذاكر العادية والاسترداد الكامل أو الجزئي، وتفصيل العادية إلى إصدار وتعديل وتقسيم مع مجموع عام، مع استقلال النقل البري والعملات.
- اعتماد D-093 لأولوية طلبات تعديل الفيزا في لوحة رئيس القسم واستخدام Pagination خادمي بدل القوائم اللانهائية.
- اعتماد D-094 لحجم صفحات القوائم التشغيلية وإبراز حالة فشل الإرسال المالي وإعادة الإرسال للجهة المخولة.
- اعتماد D-095 لأولوية الملخص التنفيذي والرسومات في الصفحة الرئيسية للـOwner، مع بقاء التنبيهات الحرجة بارزة بصورة مختصرة.
- اعتماد D-096 لفترات مقارنة لوحة الـOwner وتخصيص ترتيب وظهور عناصرها كتفضيلات شخصية قابلة للاستعادة.
- اعتماد D-097 لتصدير PDF وExcel المطابق للفلاتر والصلاحيات والعملات ضمن قوالب رسمية بهوية طريق القيصر، مع بيانات التقرير والقسم والمصدر وترقيم PDF ومن دون عبارة «سري» تلقائية.
- اعتماد D-098 لتجهيز التقارير الكبيرة في الخلفية مع حالات وإشعارات وإعادة محاولة وتنزيل محمي.
- اعتماد D-099 للاحتفاظ بملف التقرير المولد سبعة أيام ثم حذفه مع بقاء سجل طلب التصدير.
- اعتماد D-100 لعتبة 500 سجل بين التصدير المباشر والخلفي مع تحويل وقائي للتقرير الأصغر الثقيل.
- اعتماد D-101 وإغلاق المتطلبات الوظيفية الأساسية للوحات والتقارير ومؤشراتها ومقارناتها وصيغها وعروضها المحفوظة وجدولتها اليومية والشهرية.
- اعتماد D-102 وإضافة قواعد معمارية وصيانة ملزمة وتعليمات صريحة لـCodex وClaude بمنع Spaghetti Code وOverengineering ووجوب الاعتراض المهني.
- تصحيح مصفوفة إعادة إرسال المالية لتحتفظ للموظف بإعادة محاولة النقل البري الذي أنشأه فقط وفق D-054 وD-077.

- تحديث دليل الملفات وقاموس المجال ونموذج البيانات وبوابة ما قبل التنفيذ وقائمة العمل وحالة المشروع ونقطة الاستئناف لربط مواصفة الحجوزات الجديدة وتوجيه النقاش إلى قراراتها الثمانية.
- لم يُكتب كود تطبيق، ولم تُنشأ قاعدة، ولم يُثبت Laravel، ولم يُعدل `D:\RES` أو أي نظام قديم.

يسجل هذا الملف ما نُفذ فعلياً، وليس الأفكار أو البنود المقترحة.

## 2026-09-11

### أضيف

- إنشاء برومبت `T-003` وتسجيل جولة Claude جديدة لقراءة الأسئلة الوظيفية المفتوحة والأنظمة المرجعية ومراجعة حالة ONLYOFFICE وحدود VPS الخارجي، بلا كتابة أو نشر أو اعتماد تلقائي.
- اعتماد D-035 جزئياً ضمن P-03: تسجيل الدخول برمز موظف فريد وكلمة مرور، مع إظهار مساحة القسم وواجهة الدوام المشتركة بعد الدخول.
- توسيع D-035 لاعتماد قسم حالي واحد للموظف مع إمكانية نقل الحساب إلى قسم آخر دون إنشاء حساب جديد أو نقل ملكية سجلات العمل.
- استكمال D-035 باعتماد إكمال الموظف لسجلات القسم السابق المفتوحة، ثم إبقائها للقراءة فقط مع نسبتها لتقارير قسم الإنشاء.
- استكمال D-035 بحصر تنفيذ نقل الموظف بين الأقسام بـHR والـOwner، مع تمكين رئيس القسم من تقديم طلب نقل فقط وتدقيق العملية.
- استكمال D-035 باعتماد رمز موظف دائم بصيغة `CR-0001` لا يتغير عند النقل ولا يعاد استخدامه بعد إيقاف الحساب.
- اعتماد D-036 لكلمة المرور المؤقتة التي ينشئها HR أو الـOwner ويجب تغييرها عند أول دخول، ومنع تخزين كلمات المرور كنص أو بتشفير قابل للعكس.
- اعتماد D-037 كمعيار واجهة عام لحالات التحميل والفراغ والنجاح والخطأ ومنع الصلاحية، مع Skeleton وتقدم ورسائل آمنة قابلة للتصرف ومنع الفشل الصامت.
- إضافة `PRODUCT.md` لتثبيت سياق المنتج الداخلي وشخصيته ومبادئ حالات الواجهة وإمكانية الوصول.
- استكمال D-036 باعتماد 15 حرفاً حداً أدنى، وكلمة مؤقتة عشوائية صالحة 24 ساعة ولمرة واحدة، ومنع الكلمات الشائعة أو المسربة، وعدم فرض تغيير دوري إلا عند الاشتباه بكشفها.
- اعتماد D-038 وإغلاق P-03: دعم الكمبيوتر والموبايل بحد جهازين، وخمول 60 دقيقة وحد مطلق 12 ساعة، وتذكر رمز الموظف فقط، وعرض الجلسات وبيانات الجهاز وIP وإبطالها وإبطال الكل عند تغييرات الأمان والحساب.
- اعتماد D-039 جزئياً: ويب متجاوب لكل الواجهات الأساسية وتسجيل الحضور والانصراف من متصفح الموبايل بالحساب نفسه، دون تطبيق أصلي أو تقييد بالموقع أو الشبكة أو IP.
- استكمال D-039 واعتماد D-040 وإغلاق P-09: حركة الدوام تتطلب اتصالاً وتأكيد الخادم ولا تُحفظ محلياً، مع فشل واضح وإعادة محاولة آمنة ومنع التكرار.
- اعتماد D-041 جزئياً لمركز إشعارات موحد لكل الوحدات، وWeb Push للموبايل والكمبيوتر بعد الإذن، وصوت مشروط بإعدادات الجهاز، ومزامنة القراءة ومنع التكرار وحماية البيانات الحساسة في المعاينة.
- اعتماد D-042 لملخص اليوم التنفيذي التلقائي بوصفه محور لوحة الـOwner، وتأجيل تقارير الموظفين اليدوية المجمعة عند رئيس القسم إلى ما بعد النسخة الأولى مع `D:\رفع تقارير` كمرجع قرائي مستقبلي.
- اعتماد D-043 لجعل إعدادات التشغيل المتوقع تغيرها قابلة للتعديل حسب الصلاحية مع تاريخ سريان وسجل تدقيق، من دون أثر رجعي صامت أو إمكانية تعطيل ضوابط الأمان وسلامة البيانات.
- اعتماد D-044 لتقسيم ملخص اليوم بتوقيت دمشق: يوم ميلادي لأحداث العمل والمال، ويوم دوام يبدأ 06:00 لمؤشرات الحضور، مع إظهار النطاق ومنع إعادة تفسير الماضي عند تغيير الإعداد.
- استكمال D-042 باعتماد طبقات لوحة الـOwner: ملخص لكل قسم ثم انتقال إلى المؤشر أو الحدث والتفاصيل المفلترة، مع الإشعارات والتعاميم والتكليفات ورؤية تقارير جميع الوحدات وتصديرها ضمن الصلاحية، دون تصدير خام غير مقيد لقاعدة البيانات.
- اعتماد D-046 لصلاحيات تدخل الـOwner: رؤية وتصدير وتعامل على مستوى الشركة، مع عدم تنفيذ العمل اليومي بدلاً من الأقسام، وحصر التصحيح أو الإلغاء أو الأرشفة الإدارية بسبب واضح ونسخة سابقة وسجل تدقيق.
- اعتماد D-047 بعد فحص الفلو الفعلي: منع تعديل الموظف المباشر بعد الحفظ، وفصل طلب تعديل الفيزا عن تطبيق رئيس القسم له، واعتماد إرسال تذكرة الحجوزات مباشرة إلى المالية وتصحيحها حصراً لدى رئيس القسم.
- إضافة `CORE_WORKFLOW_PARITY_BASELINE.md` لتثبيت حالات الفيزا وحقول التعديل والتصحيح، وأنواع تذاكر الحجوزات وحساباتها وعرضها وإعادة إرسال المالية من الكود الحالي.
- اعتماد D-048 لمنع الحذف النهائي والتعثر الصامت، واعتماد D-049 لحصر تغيير تجربة الموظف بالواجهة مع اختبارات تطابق وظيفي، وتوثيق التحسين الداخلي لتصحيح الفيزا المرفوض قبل الاعتماد.

## 2026-09-12

### أضيف

- اعتماد D-071: الأنظمة القديمة مرجع لقواعد العمل لا قالب للكود، وإضافة إجراء إرجاع طلب الفيزا الجديد للتصحيح بسبب وحقول محددة مع بقائه `submitted` وفصله عن رفض الفيزا وطلب التعديل والمالية.
- إضافة مصطلح «إرجاع طلب الفيزا للتصحيح» إلى قاموس المجال، وإغلاق القرار المفتوح في مواصفة الفيزا والبوابة وقائمة العمل ونقطة الاستئناف.
- إضافة `VISA_WORKFLOW_SPEC.md` بعد فحص مصدر `D:\visa` قراءةً فقط: كل حقول الإنشاء، الحالات التشغيلية وحالات المراجعة والمالية، دورة طلب التعديل والرفض والتصحيح، إشعار المالية، نطاق الرؤية والتقارير، ومشاكل المصدر التي لا يجوز نقلها إلى CRM.
- تحديث بوابة ما قبل التنفيذ وحالة المشروع ونقطة الاستئناف بنتيجة فحص الفيزا وبقرار واحد مفتوح حول إرجاع الطلب الجديد للتصحيح، دون تعديل النظام القديم أو كتابة كود CRM.
- توثيق اعتماد صاحب المشروع لتوصيات T-003 في القرارات D-052 إلى D-066، من دون كتابة كود أو تثبيت Laravel أو إنشاء قاعدة بيانات.
- اعتماد المحادثة الداخلية وظيفياً في D-067، وإضافة `docs/00-context/CLAUDE_T004_PROMPT.md` لدراسة تصميمها قراءةً فقط.
- توثيق اكتمال دراسة T-004 ومراجعة Codex واعتماد قرارات المحادثة الاثني عشر في D-068، وإضافة `CLAUDE_T004_HANDOFF.md` وADR-0007.
- تحديث المتطلبات والصلاحيات والبوابة والمعمارية ونموذج البيانات وحالة المشروع ونقطة الاستئناف وفق تصميم المحادثة المعتمد.
- تسجيل ظهور Imunify360 وسجل فحص مجدول ناجح في cPanel، مع إبقاء الاستدعاء البرمجي قبل إتاحة المرفق فحصاً مفتوحاً في P-16.
- اعتماد D-069 لمسار طلب الإجازة من الموظف إلى رئيس القسم ثم HR للقرار النهائي، مع رفض مباشر بلا إرجاع وصلاحية Owner نهائية استثنائية ومسببة ومدققة.
- اعتماد D-070 لتمكين رئيس القسم من ترقية مستخدمي قسمه بين موظف ورئيس قسم فقط، مع إشعار Owner وتقرير وسجل تدقيق وحدود تمنع تجاوز القسم والأدوار العليا.
- تحديث المتطلبات والصلاحيات والبوابة والمعمارية ونموذج البيانات وحالة المشروع ونقطة الاستئناف ولوحة المهام وفق القرارات الجديدة.
- اعتماد D-050 لمعالجة الضغط المزدوج وانقطاع الاتصال والنتيجة غير المحسومة وفشل المرفق والبريد بهوية محاولة ثابتة وحماية ملزمة في الخادم وقاعدة البيانات.
- اعتماد D-051 للحفاظ على العرض الخاص للاسترداد في واجهات وبريد الفيزا والحجوزات، مع تثبيت اختلاف الحقول والحساب بين المجالين.
- إضافة مصفوفة سيناريوهات التكرار والانقطاع والاسترداد إلى خط أساس التطابق وبوابة الاختبارات قبل التنفيذ.

### عُدّل

- تحديث قاموس المجال والمعمارية وبوابة ما قبل التنفيذ وقائمة التخطيط وحالة المشروع ونقطة الاستئناف لتسجيل الجزء المعتمد وما بقي مفتوحاً من P-03.
- تنظيف حالة المشروع ونقطة الاستئناف ولوحة المهام من أسئلة أُغلقت، وتثبيت أن السؤال الوظيفي التالي هو صلاحية إبطال السجل.
- تحديث المتطلبات والصلاحيات ونموذج البيانات للفصل بين نقل حساب الموظف بين الأقسام ونقل ملكية السجل الممنوع في النسخة الأولى.
- إضافة تذكير مرتب لمرحلة اعتماد Laravel وفحوص الاستضافة وGit وCI/CD بعد إنهاء الأسئلة الوظيفية، دون فتح التنفيذ أو التثبيت.
- تسجيل اكتمال مراجعة Codex المستقلة للمهمة T-002؛ ثم اعتُمد اتجاهها في D-066 من دون كتابة أو تثبيت أي كود.
- تحديث المتطلبات والمعمارية وبوابة ما قبل التنفيذ وقوائم الاستئناف بقراري الأمان وتجربة الخطأ والتحميل، مع إبقاء قواعد كلمة المرور والجلسات التفصيلية مفتوحة.
- تحديث قاموس المجال والمتطلبات والمعمارية ونموذج البيانات والبوابة وقوائم التخطيط ونقطة الاستئناف لتثبيت قرار الاتصال للدوام وأساس مركز الإشعارات، دون كتابة كود أو تثبيت حزم.
- تحديث قاموس المجال والمتطلبات والبوابة وخارطة الطريق وقوائم التخطيط والاستئناف للفصل بين ملخص الـOwner التلقائي في النسخة الأولى وتقارير الموظفين اليدوية المؤجلة.
- تحديث المتطلبات والصلاحيات وبوابة ما قبل التنفيذ وحالة المشروع ونقطة الاستئناف لتثبيت بنية لوحة الـOwner ونطاق التصدير، ونقل السؤال التالي إلى حدود تدخله التشغيلي.
- تحديث قاموس المجال واكتشاف الأنظمة والأدلة والبوابة وقائمة التخطيط لتصحيح الخلط بين اقتراح الموظف والتعديل الفعلي للسجل.

## 2026-09-10

### أضيف

- إنشاء `CLAUDE_T002_PROMPT.md` وتسجيل T-002 كمهمة Claude لتقييم CRM الكامل مقابل Laravel المخصص والمكونات المفتوحة المصدر، مع حظر التثبيت والكود وحصر المخرجات في وثائق البحث والتسليم.
- إضافة `OPEN_SOURCE_REUSE_REVIEW.md` ومسار إلزامي لتقييم CRM كامل ومكتبات Laravel الناضجة قبل التنفيذ، مع معايير للترخيص والتوافق والموارد والأمان وقابلية الترقية.
- إنشاء `docs/00-context/CURRENT_HANDOFF.md` كنقطة استئناف دائمة للمساعدين، وتسجيل أن المتابعة التالية تبدأ من قرار الهوية والمصادقة P-03.
- تسجيل اكتمال تسليم Claude للمهمة `T-001` واكتمال مراجعة Codex المستقلة، مع إبقاء قبول المهمة رهن مناقشة النتائج مع صاحب المشروع.
- اعتماد القرار D-033: منشئ الطلب أو التذكرة هو الموظف المستلم والمسؤول عنه حتى نهاية الدورة، ولا يوجد نقل بين الموظفين أو مالك مستقل في النسخة الأولى.
- اعتماد القرار D-034: حفظ القيم بعملتها الأصلية وعرض المجاميع المالية لكل عملة على حدة، دون عملة أساس أو أسعار صرف أو تحويل في النسخة الأولى.

### عُدّل

- تحويل ADR-0005 من مقترح إلى معتمد، وتحديث المتطلبات والصلاحيات وبوابة ما قبل التنفيذ وقائمة التخطيط وقاموس المجال بما يزيل مفهوم النقل أو المالك المنفصل.
- تحويل ADR-0006 من مقترح إلى معتمد، وتحديث المتطلبات والبوابة وقائمة التخطيط ونموذج البيانات وقاموس المجال بما يمنع جمع العملات المختلفة.
- تحديث لوحة المهام وحالة المشروع لتعكسا اكتمال المراجعتين وبدء مرحلة اعتماد نتائج T-001 بنداً بنداً.

## 2026-09-09

### أضيف

- إنشاء مشروع مستقل باسم `caesar-crm`.
- إنشاء هيكل توثيق Markdown.
- توثيق حدود المشروع والقرارات الأولية.
- إضافة ملفات الحالة والمتطلبات والصلاحيات والمعمارية والبيانات وخارطة الطريق.
- إضافة تعليمات تحديث التوثيق بعد كل خطوة.
- إضافة قرار استخدام تدفقات الأنظمة الحالية كمراجع قرائية فقط.
- إضافة متطلب قابلية توسعة CRM لأقسام جديدة.
- إضافة ملف اكتشاف مستقل لتوثيق التدفقات والأنماط المشتركة والفروق.
- تثبيت استمرار الأنظمة الثلاثة في العمل طوال بناء CRM.
- إضافة بوابة مستقلة لأي تشغيل موازٍ أو ترحيل أو استبدال مستقبلي.
- إضافة ملف اكتشاف الاستضافة وقائمة المعلومات اللازمة قبل اعتماد التقنية والنشر.
- توثيق نتيجة MultiPHP Manager: PHP 8.2 افتراضي، وإتاحة الاختيار لكل نطاق حتى PHP 8.5.
- توثيق توفر مثبت Laravel في Softaculous كخيار غير معتمد، دون تنفيذ التثبيت.
- توثيق توفر Terminal وCron وGit وأدوات قواعد البيانات وJetBackup وسعة النطاقات الفرعية.
- تسجيل استخدام القرص وحد عدد الملفات، ووضع تقييم استضافة أولي `مناسبة بقيود`.
- توثيق قيم PHP INI الحالية والتنبيه إلى عدم تعديل Home Directory وإلى انخفاض حد رفع الملفات للـCRM.
- توثيق حدود CPU والذاكرة والعمليات وI/O وقواعد البيانات وفعالية SSL على الحساب.
- اعتماد الفيزا والحجوزات والدوام ضمن النسخة الأولى، مع الدوام كوحدة عامة لجميع الموظفين.
- توثيق عدد المستخدمين والحمل اليومي والتزامن وأنواع المرفقات المتوقعة.
- اعتماد التحديث الدوري والتنبيهات العادية دون WebSockets للنسخة الأولى.
- إضافة مقترح قابلية النقل بين الاستضافات وDocker الاختياري للتطوير أو VPS.
- اعتماد D-014 لقابلية النقل وسلامة البيانات، وإضافة ADR-0002 وضوابط migrations والنسخ والاستعادة.
- إضافة جدول مناقشة 2026-09-10 لإغلاق المتطلبات والتدفقات والصلاحيات والتقارير قبل البرمجة.
- إضافة `CLAUDE.md` كنقطة دخول وضوابط عمل Claude داخل المشروع.
- إضافة بروتوكول تعاون ولوحة مهام لمنع تداخل عمل Codex وClaude.
- اعتماد D-015 لملكية المهمة والمسارات والتسليم والمراجعة قبل قبول العمل المفوض.
- تحديث بروتوكول الفريق ليكون Claude مسؤولاً عن التخطيط والمراجعة، وCodex مسؤولاً عن التنفيذ والاختبارات والإصلاحات والتوثيق.
- إضافة دورة نقاش للملاحظات وترشيد استدعاء Claude إلى نقاط التخطيط والمراجعة عالية القيمة.
- اعتماد القرار D-016 لتوزيع الأدوار الجديد.
- توضيح أن Claude يستطيع تنفيذ تعديلات صغيرة محددة، مع مراجعة Codex وعدم المراجعة الذاتية.
- اعتماد القرار D-017 كاستثناء منظم للتعديلات الصغيرة.
- توثيق تسمية طلبات الفيزا وتذاكر الحجوزات، والواجهة العربية والإنجليزية، وحد 10MB للملف، واعتماد القرار D-018.
- توسيع اكتشاف الأنظمة الحالية ليشمل التدفقات الفعلية وصلاحيات الموظف والأدمن أو HR والتقارير.
- تسجيل الفروق التي لا يمكن نسخها تلقائياً إلى أدوار الموظف ورئيس القسم والـOwner.
- اعتماد القرارات D-019 إلى D-022 لرؤية الموظف وHR والمالية وعدم وجود سجل عميل مركزي والتقارير والمرفقات المتعددة.
- تفصيل الفرق التشغيلي بين رئيس قسم الفيزا ورئيس قسم الحجوزات، وفصل صلاحيات الأدمن العامة التي لا تنتقل تلقائياً.
- توثيق قواعد المرفقات المرصودة: الفيزا متعدد حتى 10 ملفات بحد 8MB حالياً، والحجوزات متعدد بحد 10MB، مع اعتماد 10MB للملف في CRM.
- اعتماد القرارات D-023 إلى D-025: عشرة مرفقات، رؤية الموظف لأرقام سجله، النقل البري، إدارة رئيس القسم لمستخدمي قسمه، وملخص الـOwner التنفيذي.
- إضافة `CONTEXT.md` لتعريف مصطلحات المستخدم والموظف ورئيس القسم والـOwner وطلبات الفيزا وتذاكر الحجوزات والنقل البري دون تفاصيل تقنية.
- إضافة `DATABASE_STRATEGY.md` كتوصية مفصلة للمحرك والأداء والأمان والنسخ والاستعادة.
- إضافة ADR-0003 بحالة مقترح لقاعدة علائقية واحدة مستقلة على MySQL أو MariaDB بإصدار LTS مدعوم.
- تسجيل المقترحات D-026 إلى D-028 دون اعتمادها بعد.
- تحديث اكتشاف الاستضافة بمتطلبات إصدار قاعدة البيانات و`mysqldump` ومستخدمي Runtime/Migrations وسياسة JetBackup.
- تحويل D-006 وD-026 وD-027 وD-028 إلى قرارات معتمدة بناءً على موافقة صاحب المشروع.
- تثبيت Laravel كإطار التطبيق ومنع بناء CRM بأسلوب PHP خام، مع إبقاء رقم الإصدار رهناً بفحص الخادم.
- تحديث ADR-0003 واستراتيجية قاعدة البيانات ونموذج البيانات والاستضافة وحالة المشروع لتعكس الاعتماد.
- التحقق من MariaDB `10.11.18` وComposer `2.10.3` وPHP CLI `8.2.33` من لقطات الخادم.
- توثيق أن PHP `8.4.24` الظاهر داخل phpMyAdmin يخص بيئته الداخلية ولا يثبت نسخة نطاق CRM.
- تحديث قرار القاعدة إلى المحرك الفعلي، وتثبيت ضرورة `utf8mb4` صراحةً لأن افتراضي الخادم الظاهر `latin1`.
- إضافة ملخص جلسة التأسيس كنقطة استئناف منظمة لـCodex وClaude.
- اعتماد D-029 لمنع بدء كود التطبيق أو قاعدة البيانات أو تثبيت Laravel قبل اكتمال النقاشات وموافقة صاحب المشروع.
- إضافة `PRE_IMPLEMENTATION_GATE.md` وترتيب موضوعات النقاش من التدفقات إلى الصلاحيات والتقارير والواجهة والبيانات والتشغيل والاختبارات.
- توضيح D-012 بأن الدوام خدمة مشتركة واحدة لجميع الأقسام الحالية والمستقبلية، وإضافة تعريفه إلى قاموس المجال.
- إضافة ملف نقاش عرضي للأمان والكاش والاختبارات والذكاء الصناعي وAPI الطيران والأخطاء وGit/CD، مع إبقاء توصياته غير معتمدة حتى موافقة صاحب المشروع.
- اعتماد D-030 لمسار CI/CD العام مع Staging تلقائي وبوابة بشرية للإنتاج وBackup وRollback، وإبقاء منصة Git وربط cPanel وتفاصيل Pipeline لنقاش لاحق مع Claude.
- اعتماد D-031 كمتطلب للنقل المخطّط السريع: مصدر كتابة واحد، مزامنة نهائية، `RPO = 0` للمعاملات المحفوظة، ونافذة منع كتابة مستهدفة لا تتجاوز خمس دقائق.
- توثيق الفرق بين نشر الكود بلا توقف، ونقل الاستضافة المخطّط، والتعافي من عطل مفاجئ الذي يحتاج Standby وReplication لتحقيق Failover فوري.
- إضافة نقاش Cloudflare إلى Backlog ليغطي DNS وProxy وSSL وWAF وRate Limiting والكاش وتحويل الـOrigin.
- اعتماد D-032 وADR-0004 لاستخدام Cloudflare Free مبدئياً أمام CRM الداخلي، مع `Full (strict)` وكاش للأصول العامة فقط وحماية سجلات البريد والأنظمة الحالية أثناء أي تغيير DNS.
- تأجيل Cloudflare Pro وCloudflare Access والتوسع خارج الشركة، وإضافة Runbook الربط الآمن إلى بوابة ما قبل التنفيذ.
- إنشاء `CLAUDE_REVIEW_PROMPT_T001.md` وتسجيل المهمة `T-001` كمراجعة تخطيطية كاملة مجدولة لـClaude، مع منع الكود والتعديلات المباشرة واشتراط تسليم ملاحظات مرقمة يراجعها Codex والمستخدم.
- إنشاء محادثة مستقلة ومثبتة بعنوان `مراجعة خطة Caesar CRM مع Claude` وتسجيل معرفها في لوحة المهام لتكون نقطة التنسيق والاستئناف للمهمة `T-001`.
- تصحيح نطاق `T-001` وفق توضيح صاحب المشروع: Claude يقرأ المشروع كاملاً ويفكر ويصحح وثائق الخطة والمعمارية ضمن مسارات محددة، ثم يراجع Codex تعديلاته ويتولى التنفيذ؛ يبقى الكود والقرارات المعتمدة والأنظمة القديمة خارج كتابة Claude.
# 2026-10-06 ORG1c-2b candidate

Shared RecoveryEmailDelivery now drives unchanged Owner wrapper and isolated staff delivery command. Shared staff setup test fixture and real MariaDB delivery tests added. Claude ACCEPT, strict database acceptance pending. No scheduling or live delivery/publication; HTTP next.
# 2026-10-27 — S-06-C1 candidate

Head-only air-ticket scalar/fare correction backend, additive revision migration54 and immutable correction finance notices implemented with Claude; independent review/local checks completed, real MariaDB acceptance pending. No HTTP/UI/file correction or deployment. [Scope and evidence](../00-context/S06_TICKET_CORRECTION.md).
# 2026-11-06 — واجهة الأونر التفاعلية، مرشح محلي غير منشور

- ربط التصميم المعتمد بواجهة Laravel الفعلية، مع شارتات Vuexy الأربعة، عدادات دخول ثابتة العرض، رأس موبايل مختصر، وروابط إلى صفحات الأقسام الكاملة.
- قراءة يومية خاصة بالأونر تحافظ على نطاق القسم وحدود دمشق، وعلى فصل الخدمات والريفوند والعملات ودقة DECIMAL. لا ترحيلات أو تغيير صلاحيات أو بيانات حسابات.
- قائمة الجرس من صندوق تقويم الأونر الحالي مع علامة قراءة شخصية. التحميل قبل الرسم وبدون انتظار أدنى؛ غياب JavaScript أو فشل رسم اختياري لا يحجب الأرقام الأصلية.
- مراجعتا المصدر وتسوية الملاحظات والفحص المحلي مكتملة، CI/MariaDB والنشر لم يثبتا بعد. مرجع النطاق: `docs/00-context/OWNER_VUEXY_LIVE.md`.

2026-11-14 — تحديث توقعات عدد الترحيلات في فحوص MariaDB المعزولة للدوام من 72 إلى 73 بعد إضافة ترحيل استرداد الفيزا 073؛ لم يتغير كود التطبيق أو المخطط.

2026-11-14 — إضافة تقرير مالي للفيزا للمالك ورئيس القسم للقراءة فقط، يحسب حركة الاعتماد والتصحيح من إشعارات مجمدة، ويفصل العملات والمبالغ المستردة والفلاتر. أضيف فحص MariaDB للتقرير؛ لا تصدير في VR2-A ولا ترحيل جديد.

2026-11-14 — تحديث توقعَي اختبارات واجهة تعديل الفيزا ليشملا حقلي الاسترداد عند اختيار الحالة وإرجاعها للتصحيح؛ لا تغيير في سلوك الطلب.

2026-11-14 — إضافة تنزيل تقرير الفيزا بصيغتي PDF وExcel من نفس البيانات المجمدة والفلاتر، مع أقسام العملات ومراجع التصحيحات والمبالغ المستردة وصلاحيات القراءة وحد مباشر 5000 صف. لا ترحيل أو اعتماديات جديدة.

2026-11-14 — VR2-B: removed mPDF table packing after CI runtime failure; corrected XLSX archive test for internal VML. Report data and permissions unchanged.

2026-11-14 — VR2-B: narrowed Excel hyperlink assertion to actual XML links while retaining the literal hostile-text regression case.

2026-11-14 — VR2-B: corrected escaped-quote comparison in the Excel literal text test.

2026-12-15 — تستخدم رسائل أرغو الجديدة اسم المرسل الإنجليزي المسجل ثم العربي عند غيابه. يظهر العنوان والوصف قبل بيانات البلاغ في النسختين الإنجليزية النصية والمنسقة مع إبقاء المحتوى بلغته. حُجزت مساحة أيقونة البحث وفق اتجاه الصفحة.
