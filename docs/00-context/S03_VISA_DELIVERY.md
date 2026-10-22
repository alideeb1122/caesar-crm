# S-03 — تنفيذ الفيزا بدفعات محدودة

2026-10-22 latest VERIFIED bounded workflow V-CHG3 b1f5681/runtime d8a0418: employee operational proposal/selected-field resubmission and head Vuexy queue/comparison/decision/history wired to accepted backend54cb7bd. ActualMariaDB39800596656 SUCCESS10HTTP548assertions initial/full, oldgatesgreen; generalCI39800596397 allthreejobsSUCCESS with aggregateAPIpendingatlastcheck. [Canonical acceptance and limits](S03_VISA_CHANGE_UI.md). Previous V-REV3 entryUI2373382, financialrecipientsettingsec51194 and snapshotstorage3fe9910 remain accepted, not missing as historicalnotesbelow imply. Next actualfinancialsender/recipientattempts/tracking/retry/alerts and internalworkflow notifications, replacementintake, locked admin correction/void/archive/reports and complete role/transport/hosting test. Actualscanner excluded from thisstage, nofake readiness. Fullvisa/Sheet قيد التنفيذ; Ownerrecovery reminder notdue, no hostingchange.

2026-10-21 latest accepted code: V-REV2 entry-correction backendd20fd06, after accepted persistence/UX/payment slices. CI39506421646+MariaDB39506421529 SUCCESS,48backend tests/1654assertions initial/full passes, preceding gates green. [Contract and evidence](S03_VISA_ENTRY_CORRECTION.md). Browser flow still needs review attachment integration, Vuexy employee/head views/history and notifications. Change/locked administrative correction/void/archive and actual scanner/finance/reporting remain incomplete. No hosting change; fullvisa/Sheet قيد التنفيذ, owner recovery reminder not due. Older checkpoints below historical.

2026-10-21 latest accepted code: V-REV1 review persistence on3baccd1, following accepted UX/payment slices. CI39499801119+MariaDB39499801006 SUCCESS;142review tests/882assertions three passes. [Contract, review, evidence and limitations](S03_VISA_REVIEW.md). This is storage only: employee/head review services and Vuexy views, change/locked correction, actual scanner and finance remain incomplete. No new hosting change. Sheet قيد التنفيذ; no FULL visa closure and no owner-recovery reminder due. Older latest/candidate notes below are historical.

2026-10-18 latest accepted **V2-c employee Vuexy UI**, sourcece0b9b3c765856f8298b811e13dd1093e31f9941: create with private pending files, own scoped list/detail and actual transition history AR/EN. CI39119500476+MariaDB39119500437 SUCCESS,18newDBcases/577assertions initial/isolated/full passes, preceding gates intact. Full evidence/limitations S03_VISA_EMPLOYEE_UI.md. No hosting/live changes or full-visa completion; head review, actual scanner before readiness, and finance still later. Sheet remains قيد التنفيذ. Owner recovery reminder not due until FULL visa closure.

آخر خطوة 2026-10-18: V2-b خلفية إنشاء موظف الفيزا واستقبال المرفقات الخاص pending_scan مقبولة على f5487349 بعد CI39073644662 وMariaDB39073644664 (101اختباراً/976تحققاً ثلاث مرات، وكل البوابات السابقة ناجحة). [التفاصيل والأدلة](S03_VISA_CREATE_BACKEND.md). لم تبدأ واجهة إنشاء الطلب/قائمته/تفاصيله ومراحله V2-c بعد، ولا ماسح حقيقي أو جاهزية رئيس/مالية أو نشر حي. الفيزا غير مكتملة، فلا يرسل تذكير استعادة الأونر الآن. التالي تسجيل وتنفيذ واجهة الموظف من Vuexy المشتراة مع نفس مفتاح الإرسال عند إعادة المحاولة.

تاريخ التكليف: 2026-10-17. المالك طلب التنفيذ على دفعات تناسب حدود الجلسة، مع إسناد الجزء الأكبر إلى Claude ومراجعة Codex المستقلة.

## ثوابت النطاق

- القواعد ونموذج البيانات المعتمدان لا يعاد تصميمهما. المرجع [مواصفة الفيزا](../01-planning/VISA_WORKFLOW_SPEC.md) و[مخططها](../02-architecture/data-model/03-visa-requests.md).
- خدمة النقل البري داخل طلب الفيزا موجودة في النطاق: علم `requires_transport_route` صريح ولقطته على الطلب، مع الانطلاق والوجهة. لا تستنتج الخدمة من اسمها.
- سجل النقل البري المستقل في الحجوزات مسار آخر؛ لا ندمج السجلين أو دورتيهما أو حقولهما المالية.
- واجهات التشغيل من Vuexy المشتراة، عربية وإنجليزية، مع حالات صادقة لما لم يربط بعد.
- لا تعديل للأنظمة القديمة أو الاستضافة أو البيانات الحقيقية ضمن هذه الدفعات المحلية. لا تلمس `tools/ops/`.

## تقسيم العمل

1. **V0 — خريطة التنفيذ المحدودة:** مطابقة المعتمد مع الكود الموجود، تثبيت النقل البري والاعتماديات، واقتراح أول شريحة قابلة للاختبار. Claude قراءة فقط؛ Codex يراجع ويثبت النطاق قبل إسناد كود.
2. **V1 — الدليل المرجعي:** الدول وأنواع الفيزا والخدمات والموردون، بما في ذلك علم النقل. يمكن تقسيم المخطط وخدمات الإدارة والواجهة إلى بطاقات مستقلة.
3. **V2 — إنشاء الطلب وعرضه:** البيانات والمسافرون والمبالغ والعملات وهوية المحاولة والتجهيز والمرفقات الخاصة؛ لا قبول وهمي لفحص الملفات. تتجزأ حسب الاعتماديات الفعلية.
4. **V3 — دورة الرئيس والموظف:** إرجاع الجديد، طلب التعديل، التصحيح، القرار ومنع التزامن، كل مسار بشريحة مستقلة.
5. **V4 — التكامل والإغلاق:** المالية والتدقيق والتقارير والصلاحيات والتحقق النهائي ضمن المعتمد؛ لا تعتبر الفيزا مكتملة قبل تحقق مساراتها بما فيها النقل.

هذه قائمة دفعات وليست وعداً بتنفيذها في جلسة واحدة. لا ينطلق عامل تلقائياً إلى الدفعة التالية.

## تذكير إلزامي عند إغلاق الفيزا

- [ ] ذكّر المالك باختبار استعادة حساب الأونر بالبريد الموثق **ومعه رمز احتياطي غير مستخدم**، ثم الدخول بالكلمة الجديدة. لا ترسل أو تسجل الرمز أو الرابط أو كلمة المرور.
- الاستعادة الذاتية للفريق ووصول إشعار تغيير كلمة المرور وتأكيد حفظ رموز الأونر وتفعيل القسم التجريبي أكدها المستخدم بالصور؛ هذا دليل قبول يدوي من المستخدم، وليس فحصاً جديداً لقاعدة البيانات أو إثباتاً لاختبار استعادة الأونر.

## الحالة الحالية

2026-10-18: **V2-a أساس حفظ الطلب متحقق** على المصدر `152acf5007d2d2cbace9fd3deab598ef0b173627`؛ CI39070127199 وMariaDB39070127154 ناجحان،131اختباراً جديداً/723تحققاً ثلاث مرات مع التراجع وإعادة الإنشاء، وجميع الفحوص السابقة باقية. جداول الطلب والمسافرين والنسخ وتاريخ الحالة فقط؛ لا نموذج موظف تشغيلي أو نشر بعد. [بطاقة الإنشاء](S03_VISA_REQUEST_CREATE.md) توثق النطاق والقيود والماسح الخاص المطلوب قبل تفعيل المرفقات. التالي هوية المحاولة والعداد وخدمة الإنشاء بشرائح محددة، مع بقاء واجهات Vuexy وسجل مراحل الطلب ضمن الاستكمال. لا عامل نشط، والتذكير مؤجل حتى اكتمال الفيزا كلها. الحالات الأدنى تاريخية.

V1-c واجهات الدليل من Vuexy وسجل تغييره المخول متحققة على المصدر `af26b97a75db7609c56b282ece3dc60cde2260c7` بعد نجاح CI39067024998 وMariaDB39067025021؛78اختباراً/1183تحققاً ثلاث مرات، مع بقاء الفحوص السابقة. المرجع [S03_VISA_CATALOG_UI.md](S03_VISA_CATALOG_UI.md). لا طلبات فيزا تشغيلية أو نشر ولا عامل نشط. التالي V2-a، ثم إنشاء الطلب ومراحل مراجعته الحقيقية؛ لم يبدأ تلقائياً.

V0 وV1-a و**V1-b1 مكتملة ومتحققة ككود دليل وإدارة**؛ مصدر الخدمات `0677d273e8da83391d1be7c9e3dd288d6a4e2f15` اجتاز CI وMariaDB الصارمة بعد تنفيذ Claude ومراجعة Codex. لا عامل نشط. التالي V1-c: واجهات الدليل من Vuexy الجديدة بالعربي والإنجليزي، تسجل وتنفذ كشريحة مستقلة. لا طلبات فيزا تشغيلية أو نشر لهذه الدفعات بعد.

تفاصيل V1-a ضمن القواعد القائمة: الاسم العربي مطلوب، والإنجليزي اختياري وفق D-149 «عند توفره»، و`normalized_name` مفتاح مقارنة الاسم العربي. توحيد النص الفعلي يأتي بخدمة الدليل لاحقاً؛ لا ندعي أن قيد الفريدة وحده ينفذ التطبيع، ولا نضيف فريدة جديدة للاسم الإنجليزي. الدليل عالمي بلا عمود قسم غير منصوص عليه. تعطيل دولة ذات أبناء فعالين ومنع نقل عنصر مستخدم وتدقيق التعديل تبقى شروط خدمة V1-b، لا ادعاءات لهذه الجداول وحدها.

## تسليم V1-a من Claude (2026-10-17)

الحالة: تنفيذ مكتمل محلياً بانتظار مراجعة Codex وCI MariaDB الصارم؛ **ليس قبول MariaDB**. لا git add/commit/push، ولا `tools/ops/`، ولا قاعدة أو استضافة.

الملفات:

- `database/migrations/2026_10_17_000015_create_visa_countries_table.php`، `..._000016_create_visa_suppliers_table.php`، `..._000017_create_visa_types_table.php`، `..._000018_create_visa_services_table.php`: جدول واحد لكل ملف بنمط `departments`، رفض غير MariaDB، `name_ar` مطلوب غير فارغ، `name_en` إما NULL أو غير فارغ، `normalized_name` بترتيب `utf8mb4_bin` غير فارغ وبلا مسافات طرفية (فحص BINARY، لا Regex يدعي التطبيع)، حالة `active/inactive`، فهرس `(status, display_order, id)`. فريدة `normalized_name` عالمياً للدول والموردين، و`(country_id, normalized_name)` مع FK `RESTRICT/RESTRICT` إلى `visa_countries` للأنواع والخدمات. `visa_services.requires_transport_route TINYINT(1) NOT NULL` بلا افتراضي و`CHECK IN (0,1)`؛ لا `service_category` ولا حقول مسار في الدليل. `down()` يرفض حذف جدول معبأ كنمط `000014`.
- `tests/Feature/VisaCatalogSchemaTest.php`: حارس `CRM_MARIADB_TEST` ومعاملات بلا Mocks؛ عقد التخزين والأعمدة/الافتراضيات/الفهارس، FK الوحيدة، رفض الحالة والأسماء الفارغة والإنجليزي الفارغ والمفتاح المحشو (4025) والعربي NULL والعلم NULL (1048) والعلم 2 (4025) والعلم المحذوف (1364)، قبول حالتي العلم والإنجليزي NULL، تكرار عالمي/ضمن الدولة (1062) مع قبول الاسم نفسه بدولة أخرى، FK مفقود (1452) وحذف/تحديث الدولة الأم (1451)، ورفض التراجع المعبأ مع بقاء المعاملة.
- `.github/workflows/mariadb-contract.yml`: خطوة أولى مخصصة للاختبار؛ خطوة تراجع معزول `--step=4` تتحقق من غياب الجداول الأربعة وبقاء 13 جدولاً سابقاً و14 سجل migration، ثم إعادة الإنشاء و18 سجلاً وإعادة الاختبار؛ زيادة أول تراجع في كل كتلة قائمة بمقدار 4 (5,6,8,10,12,13,14,15,16) مع بقاء التراجع المتسلسل `--step=1`؛ فحص غياب الدليل بعد `migrate:reset` وتشغيل الاختبار بعد الإنشاء الكامل. لم يحذف أو يضعف أي فلتر أو فحص.

النتائج المحلية: `php -l` للملفات الخمسة نظيف؛ `pint --test` ناجح؛ `git diff --check` نظيف للملفات المتتبعة. `php artisan test`: 1306 اختبار، 411 ناجح، 838 متخطى، 57 خطأ كلها `Class "ZipArchive" not found` في اختبارات أدوات النشر لغياب امتداد zip محلياً، خارج النطاق. `VisaCatalogSchemaTest`: 45 متخطى محلياً بلا MariaDB.

مخاطر للمراجعة: رموز الأخطاء الدقيقة (خاصة 1364 للعلم المحذوف المعتمد على `strict` في `config/database.php`) وتنفيذ فحص BINARY TRIM ومطابقة `COLUMN_DEFAULT` لم تثبت إلا على CI؛ لم يُتحقق من أي سير CI آخر غير هذا الملف. لا اختبار عدد migrations خارج هذا الملف يحتاج تعديلاً حسب البحث.

### مراجعة Codex المستقلة

- قرئ كامل الاختبار والجداول الأربعة وفرق CI. لا تغيير لاختبارات سابقة أو إضعاف لمرشحاتها؛ تحافظ زيادة خطوات التراجع على الجداول المستهدفة تاريخياً.
- أصلح Claude قبل التسليم تكرار الدولة في fixture الإنجليزي الاختياري باستخدام دولة واحدة صريحة. شدد Codex قيود الحالة الجديدة إلى مقارنة بايتات (لمنع قبول مسافة طرفية رغم PAD SPACE) وأضاف ثماني حالات رفض للمسافة وحالة الأحرف؛ ووضح أن خدمة توحيد الأسماء لم تُنفذ بعد.
- رفض التراجع عن جدول معبأ مقبول لاتساقه مع migration000014 وحماية بيانات الدليل، وليس تغييراً في سياسة النسخ أو إذناً لتشغيل تراجع حي.
- فحص Pint وصياغة ملفات PHP الخمسة و`git diff --check` ناجحة. أعاد Codex الفحص الكامل بـ`php -d extension=zip vendor/bin/phpunit --no-progress`: 1314 اختباراً، 468 ناجحاً، 846 متخطى حسب البيئة، 3428 تحققاً، بلا فشل؛ منها 53 حالة دليل جديدة متخطاة لغياب MariaDB. نجحت اختبارات Node الـ21. زالت أخطاء ZIP كلها بتشغيل الامتداد الفعلي، ولم يُعفَ أي فشل. فحص MariaDB الصارم للرأس النهائي مطلوب قبل قبول المخطط.
- بوابة CI العامة راجعت: الاختبارات وبناء الحزمة دون نشر. لا V1-b ولا رفع أو تعديل الاستضافة بهذه الدفعة.

### القبول النهائي لـV1-a

- [CI العام 39020814007](https://github.com/alideeb1122/caesar-crm/actions/runs/39020814007) و[MariaDB الصارم 39020813980](https://github.com/alideeb1122/caesar-crm/actions/runs/39020813980)، job `117362078909`، ناجحان لنفس المصدر `eae2cd4`؛ تفاصيل الانتظار السابقة أعلاه تاريخية.
- دليل الفيزا: **53 اختباراً / 265 تحققاً** نجحت ثلاث مرات: أولياً، وبعد التراجع المعزول عن الجداول الأربعة وإعادتها، وبعد التراجع الكامل وإعادة الإنشاء. لا اعتماد على تخطي البيئة المحلية.
- بقيت فحوص الهوية `556/8524` والبريد `42/735` والتفعيل والجلسات والأقسام `34/554` ناجحة قبل وبعد الإنشاء الكامل، والاستعادة `198/3282` نجحت أولياً وبعد تراجعها المعزول وبعد الإنشاء الكامل. كل بوابات التراجع السابقة بقيت ناجحة وبدون إضعاف شروط منع التخطي والتحذيرات.
- الخطوة التالية المحدودة **V1-b**: خدمة إدارة الدليل وتوحيد الأسماء وصلاحية الجهة المخولة والتدقيق، ضمن القواعد المعتمدة؛ تسجل مساراتها وقبولها قبل إسنادها. واجهة Vuexy للدليل شريحة تالية، ثم طلبات الفيزا. لا نشر لهذه الجداول وحدها ولا تشغيل migrations حية تلقائياً.
- نقطة التوثيق النهائية محلية بعد المصدر المختبر؛ لا يُعامل تغيير Markdown اللاحق كإصدار runtime جديد أو كنشر للاستضافة.

## S-03-VISA-V1-b1 — تسليم Claude (تنفيذ، بانتظار مراجعة Codex)

الملفات: `app/Visa/CatalogNames.php`، `app/Visa/CatalogManagement.php`، `lang/ar/visa_catalog.php`، `lang/en/visa_catalog.php`، `tests/Unit/VisaCatalogNamesTest.php`، `tests/Feature/VisaCatalogManagementTest.php`، وتسجيل صارم في `.github/workflows/mariadb-contract.yml`: استبدال الفلاتر الثلاثة `--filter=VisaCatalogSchemaTest` بـ`--filter='VisaCatalogSchemaTest|VisaCatalogManagementTest'` مع بقاء منع التخطي/الفراغ/التحذير وكل خطوات التراجع كما هي. لا migrations ولا HTTP/مسارات/واجهات ولا تبعيات أو إعدادات. غير ملتزم.

العقود العامة (`CatalogManagement`؛ الأنواع الثابتة فقط `country|supplier|type|service`، وأي نوع آخر `InvalidArgumentException`):
- `create(Session, string $kind, array $input): int` — `name_ar` مطلوب، `name_en` حاضر ويقبل null (الفراغ يحفظ null)، `status` = `active|inactive`، `display_order` بين 0 و65535، `requires_transport_route` مطلوب للخدمة فقط (قاعدة boolean: 0/1 أو `'0'/'1'` أو true/false)، `country_id` مطلوب للنوع والخدمة فقط.
- `update(Session, string $kind, int $id, array $input): bool` — استبدال كامل للحقول نفسها دون `country_id`؛ وجوده للنوع/الخدمة يرفض دائماً (`country_fixed`) حتى لو كان القيمة الحالية. يعيد false للتعديل بلا تغيير دون كتابة أو تدقيق.
- `list(Session, string $kind, array $filters = []): LengthAwarePaginator` — `search` (حتى 120)، `status`، و`country_id` للنوع/الخدمة؛ 25 بالصفحة بترتيب `display_order, id` مع `withQueryString`.
- `similar(Session, string $kind, array $input): array` — `name` مطلوب (حتى 120) و`country_id` اختياري للنوع/الخدمة؛ حتى 10 نتائج تشمل المعطل، والمطابق تماماً أولاً؛ استشاري وليس قيد تفرد.
- أي مفتاح غير متوقع (مثل `normalized_name` و`id` والطوابع و`order`) **يرفض** بخطأ `input` عام ولا يعامل كسلطة. الأخطاء مترجمة بلا تفاصيل SQL؛ 1062 يترجم فقط لاسم القيد الفريد للجدول المعني، وما عداه يمرر. البحث LIKE حرفي بـ`ESCAPE '!'` مع تهريب `!` و`%` و`_` على `name_ar` و`name_en` والمفتاح الموحد.

التوحيد (`CatalogNames` عبر `Normalizer` و`mbstring` المثبتين): يرفض UTF-8 غير الصالح و`Cc` (ومنها tab/newline) و`Cf` (bidi/LRM/RLM/ALM/ZWSP/ZWJ/ZWNJ/BOM/soft hyphen) و`Co/Cn/Zl/Zp` وCGJ ومحددات التنويع وحشوات Hangul، دون حذف صامت. العرض: NFC وطي فواصل `Zs` (ومنها NBSP) لمسافة واحدة وقص الأطراف. المفتاح: NFKC ثم lowercase ثم NFKC ثم حذف `Mn` (الحركات والشدة والسكون والألف الخنجرية وعلامات المصحف والعلامة اللاتينية التي لا حرف مركب لها) والتطويل ثم طي المسافات. لا دمج لـ أ/إ/آ/ا ولا ة/ه ولا ى/ي ولا ی/ي ولا é/e ولا الأرقام الهندية/اللاتينية؛ المسافة الداخلية محفوظة. يرفض الاسم الذي يصبح مفتاحه فارغاً أو أطول من 120 بعد توسع NFKC. المفتاح من `name_ar` وحده.

الصلاحية والأقفال والتدقيق: كل استدعاء يمر بـ`StaffSessions::transactionAsCurrent` (فحص مسبق قبل التحقق ثم مجدداً داخل معاملة الكتابة/القراءة)، ويقرأ الدور والقسم الحاليين بقفل مشترك: `is_system=1` و`key=department_head` و`code=VISA` و`status=active`، وإلا `AuthorizationException` مترجم. جلسة Owner ترفضها StaffSessions نفسها. الإنشاء الفرعي يقفل الدولة أولاً؛ تعديل الفرع يقرأ الدولة بلا قفل ثم يقفل الدولة ثم الفرع ويعيد فحص العلاقة؛ تعطيل الدولة يقفلها ثم يفحص الأنواع/الخدمات الفعالة بقراءة مقفلة حالية. يمنع الفرع الفعال تحت دولة معطلة. التدقيق في المعاملة نفسها: `visa_<kind>.created|updated`، `subject_type=visa_<kind>`، لقطة الفاعل والدور والقسم، و`department_id` NULL لأن الدليل عالمي؛ before/after للحقول المتغيرة فقط بلا أسرار.

النتائج المحلية: `php -l` نظيف للستة؛ `pint --test` ناجح؛ `git diff --check` نظيف. `VisaCatalogNamesTest` محلياً بلا intl: 6 متخطاة (`RequiresPhpExtension`)، ومع `-d extension=intl`: 40 ناجحة. `php -d extension=zip vendor/bin/phpunit`: 1334 اختباراً، 468 ناجحاً، 866 متخطى، بلا فشل؛ ومع intl أيضاً 1368/508 ناجحاً/860 متخطى. حالات MariaDB الـ14 في `VisaCatalogManagementTest` لم تشغل محلياً إطلاقاً؛ القبول يتطلب CI الصارم.

لم يتحقق منه/مخاطر: (1) اختبارات MariaDB كتبت دون تشغيل وقد تحتاج تصحيحات صغيرة على CI (أنواع القيم المرجعة، وسلوك LIKE مع `utf8mb4_unicode_ci`، واختبار انتظار القفل 1205 الذي قد يعيد Laravel محاولته حتى 3 مرات). (2) لا اختبار لفشل التدقيق بعد الإدراج لأن إحداثه يحتاج Mock أو تغيير مخطط؛ الذرية قائمة على المعاملة الواحدة. (3) ترتيب القفل users ثم departments (مشترك) يعاكس تفعيل القسم، فقد ينشأ deadlock نادر تعيد المعاملة محاولته. (4) `ext-intl` غير معلن في composer.json (خارج النطاق)، ومتاح في CI. (5) العلم يقبل true/false إلى جانب 0/1. المسارات محررة بعد هذا التسليم؛ لم يبدأ V1-c أو V2.

### تصحيح Claude بعد مراجعة Codex (يحل محل نتائج الاختبار والخطر 2 أعلاه)

- **إصلاح واجب:** التسليم الأول افترض خطأً أن `activeStaff()` تمنح جلسة تشغيلية، بينما `StaffActivation::activate` لا تمنحها؛ فكانت حالات MariaDB ستفشل أو تختبر رفض الجلسة بدل الصلاحية. أضيف في الاختبار نفسه `signedInStaff()` الذي يفعّل ثم يدخل عبر `StaffLogin::start(..., PASSWORD, device())` ويتحقق من `authenticated`، ويُستخدم لرئيس الفيزا ولحالات رفض الموظف وHR والقسم غير الفعال. لم يتغير fixture مشترك أو كود تشغيل أو سياسة التوحيد أو النطاق.
- **تغطية جديدة:** (أ) فشل تدقيق حقيقي بحقن `QueryException` لمرة واحدة عبر `beforeExecuting()` على أول `insert into audit_events` (يتعطل ذاتياً، ثم ينجح تعديل لاحق): لا صف منشأ، والصف المعدل مطابق تماماً لقطته السابقة بكل أعمدته، وعدد التدقيق ثابت، ومستوى المعاملة 0. (ب) جلسة ملغاة عبر `revokeOwn` وجلسة قديمة بعد تغير `password_hash` ترفضان قبل أي وصول للدليل. (ج) تعليق الحساب (والجلسة تبقى باطلة بعد إعادته لتغير البصمة) وتغيير الدور الحالي إلى دور Owner يرفضان.
- النتائج المحلية بالامتدادين: `php -d extension=intl -d extension=zip vendor/bin/phpunit --no-progress`: 1371 اختباراً، 508 ناجحاً، 863 متخطى، بلا فشل. المركز (`VisaCatalogNamesTest|VisaCatalogManagementTest`) مع intl: 40 ناجحة و17 حالة MariaDB متخطاة لغياب القاعدة محلياً. `pint --test` و`php -l` و`git diff --check` نظيفة. حالات MariaDB الـ17 لم تشغل إطلاقاً، والقبول ما يزال بانتظار CI الصارم.
- المخاطر 1 و3 و4 و5 أعلاه باقية. المسارات محررة؛ لا staging/commit/push.

### مراجعة Codex المستقلة لـV1-b1

قرئت خدمات الدليل والتوحيد والاختبارات الجديدة والترجمات كاملة وفرق CI؛ لم يغيّر اختبار سابق أو قيد قاعدة أو بوابة تخطٍ. روجعت إعادة التحقق من الجلسة/الدور/القسم ضمن المعاملة، الأقفال والدليل العالمي، حدود البحث الحرفي، وتدقيق الحقول المتغيرة فقط. أصلح Claude fixture الدخول واختبار فشل التدقيق والجلسات بعد ملاحظة Codex؛ لا اعتماد على تقرير المنفذ وحده. إعادة الفحص المستقلة بالامتدادين على PHP8.5 المحلية: 1371 اختباراً،508 ناجحة،863 متخطى حسب البيئة،3489 تحققاً؛ Pint وNode21 وdiff ناجحة. الأربعون حالة توحيد نجحت فعلياً؛ حالات الدليل الـ17 تتطلب MariaDB الحقيقية على PHP8.4 في CI، وليست مقبولة بعد.

هذه الشريحة لا تعرض حذفاً أو نقل دولة ولا تزعم فحص استخدام عنصر في طلبات لم تُنشأ جداولها بعد. قبل واجهات التشغيل تُسجل بطاقة Vuexy مستقلة (تبويبات وبحث وتشابه وأخطاء وحالات تفعيل وعلم النقل)، ولا يعود تصميم الواجهات القديم. `ext-intl` مطلوب لهذه الخدمة وموجود في بوابات CI والاستضافة المستكشفة؛ تشغيله المحلي صريح وليس fallback. لا تغيير Schema أو أنظمة قديمة أو حسابات أو استضافة، وتذكير استعادة الأونر يبقى عند اكتمال الفيزا كلها.

### القبول النهائي لـV1-b1

- المصدر الثابت `0677d273e8da83391d1be7c9e3dd288d6a4e2f15`: [CI39062699382](https://github.com/alideeb1122/caesar-crm/actions/runs/39062699382) و[MariaDB39062699264](https://github.com/alideeb1122/caesar-crm/actions/runs/39062699264)، job `117483778015`، ناجحان. جميع فقرات انتظار CI أعلاه تاريخية.
- **70 اختباراً /793 تحققاً** للدليل (53 مخططاً +17 إدارة) نجحت ثلاث مرات: أولياً، وبعد التراجع المعزول وإعادة إنشاء جداول الدليل، وبعد إعادة الإنشاء الكاملة. بذلك شغلت حالات الصلاحيات والجلسات والأقفال ومنع التعطيل والتدقيق والتراجع فعلياً، لا اعتماداً على التخطي المحلي.
- الهوية556/8524 والبريد42/735 والتفعيل/الجلسات/الأقسام34/554 والاستعادة198/3282 بقيت ناجحة في نقاطها السابقة، مع كل بوابات التراجع التاريخية دون تخفيف أو تخطٍ.
- لا عامل نشط ولا ملاحظة مانعة متبقية لهذه الشريحة. الفرع مرفوع، ولم ينشأ PR أو merge أو نشر. توثيق القبول اللاحق محلي فقط، ليس تغيير runtime جديداً.
- التالي V1-c واجهات الدليل من Vuexy المشتراة بالعربي والإنجليزي مع التبويبات والبحث والتشابه والنماذج والحالات؛ لم تبدأ. نقل العناصر وفحص استخدامها مع الطلبات غير منفذ ولا يعرض كوظيفة متاحة. اختبار استعادة الأونر يذكّر به عند اكتمال الفيزا كلها.
