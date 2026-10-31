# Caesar CRM

2026-10-31 verified S11 source `74417713581424a76eb68ddbab083a3dd2aed4ca`: workspace decluttering and responsive fixes, scoped financial attention for unknown/held outcomes without duplicate resend, and reasoned Visa administrative corrections with dedicated finance mail. GeneralCI41184471640 and realMariaDB41184471649 SUCCESS all91steps including old gates and full rollback/recreation61migrations. No hosting deployment; administrative corrections keep the same approved file set. [Acceptance and remaining limits](docs/00-context/S11_LIVE_FEEDBACK_FIXES.md). Next: attendance/calendar planning; employee calendar presentation details deferred by the user until that slice starts.

2026-10-23 verified financial tracking `5c3bc60`: purchasedVuexy head/Owner read-only lists, safe recipient/attempt history, filters and pagination. ActualMariaDB9HTTPtests470assertions passed initially and after full recreation; GeneralCI and all old gates successful. [Evidence and remaining retry/alerts](docs/00-context/S03_FINANCE_TRACKING.md). No hosting deployment or fullvisa completion.

2026-10-23 verified approved-change financial sender `920a006`: real MariaDB17tests/646assertions passed before and after full recreation, GeneralCI and all old gates successful. Includes safe per-recipient retries and branded AR/EN mail, not all finance producers or full visa completion. [Evidence and next Vuexy tracking slice](docs/00-context/S03_FINANCE_DELIVERY.md). No hosting deployment.

2026-10-23 verified financial attempt storage `b4d9f0d`:68real MariaDB tests/405assertions passed three times, generalCI and all old gates successful. This is the delivery worker's persistence foundation, not SMTP sending or full visa completion. [Current evidence and next financial slice](docs/00-context/S03_FINANCE_DELIVERY.md).

2026-10-22 verified bounded visa operational-change UI `b1f5681` (runtime `d8a0418`): employee proposal/correction and head comparison/decision/history on purchased Vuexy AR/EN. Actual MariaDB39800596656 succeeded with10HTTPtests/548assertions before and after full recreation; previous gates retained. GeneralCI39800596397 jobs succeeded, aggregate workflow status was still pending at last check. This does not complete financial sending, all visa workflows or hosting deployment. [Current evidence and remaining work](docs/00-context/S03_VISA_CHANGE_UI.md).

2026-10-21 V-REV2 backend accepted `d20fd06`: transactional entry correction, head claim/decision, immutable history and locked-version protection. CI39506421646/MariaDB39506421529 passed (48tests/1654assertions twice). No browser review screens, attachment correction or hosting activation yet. [Evidence and remaining work](docs/00-context/S03_VISA_ENTRY_CORRECTION.md).

2026-10-21 V-REV1 persistence accepted code `3baccd1`: correction rounds, proposal history and same-request review guards; CI39499801119/MariaDB39499801006 passed, including isolated/full recreation. No review services/UI or hosting deployment yet. [Evidence and next bounded slice](docs/00-context/S03_VISA_REVIEW.md).

2026-10-20 V-PAY1 accepted code `a83705d`: independent cash/location and customer/agency fields with honest legacy values, additive migration29, private uploads unchanged. CI39401427686 and real MariaDB39401427646 succeeded, including isolated and full rollback/recreation. No hosting deployment or full visa completion. [Gap review, delivery queue, artifact limits and evidence](docs/00-context/S03_VISA_PARITY_AUDIT.md).

2026-10-19 accepted UX1/UX2 source `d9582c0`: one-page Vuexy request/searchable choices/traveler count, catalogue fixes and branded identity mail. CI39225827259 and strict MariaDB39225827232 succeeded (employee21/751 three passes). No deployment; local artifact download incomplete and must be verified before use. [Acceptance, transfer limitation and next gate](docs/00-context/S03_VISA_UX.md). Older candidate notes below are historical.

2026-10-19 candidate: one-page Vuexy visa request with searchable choices and traveler count, catalogue layout fixes and branded identity email. Independent local checks and Claude source review passed; exact-source CI/MariaDB still required, no new hosted deployment. Current scope and evidence: [S03_VISA_UX](docs/00-context/S03_VISA_UX.md). Historical checkpoints below are superseded by this candidate status, not proof of full visa completion.

Latest verified slice2026-10-18: S-03 V2-c employee Vuexy UI sourcece0b9b3, CI39119500476+MariaDB39119500437 SUCCESS (18newDBcases/577assertions three passes). Request creation/private pending files/own list+detail+real timeline AR/EN; no deployment, scanner/head review/finance or full-visa completion. Evidence and next bounded slice: [S03_VISA_EMPLOYEE_UI](docs/00-context/S03_VISA_EMPLOYEE_UI.md).

نظام CRM داخلي جديد ومستقل لشركة طريق القيصر.

## الحالة الحالية

- آخر نقطة: خلفية إنشاء طلب الفيزا واستقبال المرفقات الخاص متحققة على `f5487349` وفق D-249، دون ماسح أو تنزيل أو جاهزية قرار/مالية. واجهة موظف Vuexy للاختيارات والنموذج والرفع وطلباتي والتفاصيل والمراحل منفذة محلياً وقيد MariaDB CI قبل القبول؛ [بطاقة الواجهة والأدلة](docs/00-context/S03_VISA_EMPLOYEE_UI.md). لم تنشر هذه الدفعات، وسطر V2-a الأقدم أدناه تاريخي.

- V2-a متحقق على المصدر `152acf5`: جداول طلب الفيزا والمسافرين والنسخ وسجل الحالة اجتازت CI وMariaDB الفعلية مع131اختباراً جديداً ثلاث مرات، وجميع الفحوص السابقة باقية. لم يُتح إنشاء الطلب أو فحص المرفقات أو يُنشر بعد. [النطاق والأدلة والاعتماديات التالية](docs/00-context/S03_VISA_REQUEST_CREATE.md)، ومنها اعتماد وإثبات ماسح خاص قبل تفعيل المرفقات.

- دليل الفيزا وخدماته وواجهاته من Vuexy بالعربي والإنجليزي وسجل تغييره المخول متحققة على المصدر `af26b97` ببوابتي CI وMariaDB المعزولة. يشمل الدول والأنواع والخدمات والموردين وعلم النقل، وإدارة رئيس الفيزا والصلاحيات والتوحيد والبحث والتدقيق. لا طلبات فيزا تشغيلية أو مراحل مراجعتها ولا ترحيل حي أو نشر لهذه الدفعات بعد؛ التالي إنشاء الطلب ودورته في شرائح مستقلة. التقسيم والأدلة في `docs/00-context/S03_VISA_DELIVERY.md` وواجهات الدليل في `docs/00-context/S03_VISA_CATALOG_UI.md`.

- نُشرت حزمة الاستعادة الذاتية `S-02-PASSWORD-RECOVERY` من المصدر المختبر `163d3e9` بعد نسخة احتياطية وترحيل الجدول المخطط: صفحات Vuexy للفريق والأونر، واستعادة الأونر بالبريد والرمز معاً، وإصدار الرموز وتأكيد حفظها، والإرسال المجدول. تحققت الصفحات العامة والملفات والجدولة؛ وأكد المستخدم لاحقاً بالصور استعادة حساب الفريق ووصول رابط البريد وإشعار تغيير الكلمة والدخول بالكلمة الجديدة، وحفظ رموز الأونر وتفعيل القسم التجريبي. اختبار استعادة الأونر نفسه بالبريد والرمز لا يزال مطلوباً، وتذكيره مثبت عند إغلاق الفيزا. مراجع الكود `docs/00-context/S02_RECOVERY_FINISH.md` والنشر `docs/00-context/S02_RECOVERY_PUBLISH.md` والتحقق `docs/03-delivery/VERIFICATION.md`؛ إعادة التعيين بواسطة HR ورئيس القسم مؤجلة وفق D-248.
- نُشر تصحيح Vuexy من المصدر `1de63d4` بعد المراجعة وCI/MariaDB، وتأكد receipt وملفات الواجهة العامة. مطابقة الصفحات المحمية بصرياً تحتاج تجربة الحساب؛ لا يُعد نجاح النشر قبولاً بصرياً. سجل النشر والتنظيف في `docs/00-context/S02_VUEXY_PUBLISH.md`.
- مخطط قاعدة البيانات والفلو معتمدان؛ migrations الهوية موجودة، ولا يعني ذلك اكتمال migrations وحدات الفيزا والحجوزات والدوام أو ربطها التشغيلي.
- الأنظمة الحالية خارج نطاق التعديل.

## التجهيز المحلي

يتطلب المشروع PHP 8.4 وComposer 2. من checkout نظيف:

```bash
composer install --no-interaction --prefer-dist
php -r "copy('.env.example', '.env');"
php artisan key:generate
php -r "is_file('database/database.sqlite') || touch('database/database.sqlite');"
php artisan test
php artisan serve
```

هذه الإعدادات محلية فقط. تستخدم Staging قاعدة MariaDB مستقلة وملف `.env` خاصاً خارج Git.

## المبادئ الثابتة

1. المشروع مستقل بالكامل عن الأنظمة الحالية.
2. لا نعدّل الأنظمة الحالية أو قواعد بياناتها ضمن هذا المشروع.
3. تبقى أنظمة الفيزا والحجوزات والدوام تعمل بشكل طبيعي طوال فترة بناء CRM.
4. لا يحدث انتقال أو إيقاف أو ربط عند اكتمال CRM إلا بقرار وخطة مستقلة معتمدة.
5. القرارات المعتمدة تُسجّل في ملفات Markdown قبل البناء عليها.
6. بعد كل خطوة تُحدّث حالة المشروع والملفات المتعلقة بها.
7. لا نكرر المعلومة في عدة ملفات؛ نضعها في مصدرها الأساسي ونربط إليها.
8. التطبيق يُبنى بإطار Laravel؛ لا يُسمح ببناء النظام الجديد بأسلوب PHP خام من دون Framework.
9. لا يبدأ كود التطبيق أو إنشاء قاعدة البيانات قبل اكتمال بوابة ما قبل التنفيذ واعتماد صاحب المشروع بدء البرمجة صراحةً.

## نقطة البداية في كل جلسة

اقرأ بالترتيب:

1. `README.md`
2. `CONTEXT.md` عند مناقشة المصطلحات أو نموذج البيانات.
3. `docs/00-context/PROJECT_STATE.md`
4. عند وجود عمل مشترك: `docs/00-context/COLLABORATION.md` ثم `docs/00-context/TASK_BOARD.md`.
5. الملف المتعلق بالمهمة الحالية فقط، حسب دليل الملفات أدناه.

## دليل الملفات

| الحاجة | الملف |
|---|---|
| معرفة أين وصل المشروع وما الخطوة التالية | `docs/00-context/PROJECT_STATE.md` |
| مراجعة خلاصة جلسة التأسيس وقراراتها | `docs/00-context/SESSION_SUMMARY_2026-09-09.md` |
| معرفة لغة المجال ومعنى المصطلحات | `CONTEXT.md` |
| مراجعة القرارات المعتمدة | `docs/00-context/DECISIONS.md` |
| عرض الدراسة التنفيذية على الإدارة | `docs/04-presentations/CAESAR_CRM_EXECUTIVE_STUDY.html` |
| معرفة قواعد التعاون بين Codex وClaude | `docs/00-context/COLLABORATION.md` |
| تجهيز مرجع مراجعة Claude لكل بطاقة تنفيذ | `docs/00-context/CLAUDE_TASK_REVIEW_TEMPLATE.md` |
| مراجعة Claude وتسوية ملاحظات أساس S-01 | `docs/00-context/S01_CLAUDE_REVIEW.md` |
| معرفة مالك كل مهمة ومساراتها وحالتها | `docs/00-context/TASK_BOARD.md` |
| تعليمات Claude الخاصة بالمشروع | `CLAUDE.md` |
| تحديد نطاق ومتطلبات النظام | `docs/01-planning/REQUIREMENTS.md` |
| مراجعة اتجاه تجربة وواجهة المستخدم ومسودة الـWireframes | `docs/01-planning/UX_DESIGN_BRIEF.md` |
| مراجعة مخططات الشاشات منخفضة الدقة حسب الدفعات | `docs/01-planning/UX_WIREFRAMES.md` |
| معرفة ما يجب إغلاقه قبل أول سطر كود | `docs/01-planning/PRE_IMPLEMENTATION_GATE.md` |
| مراجعة نطاق ومعايير قبول أول بطاقة تقنية S-01 | `docs/01-planning/S01_ACCEPTANCE_CRITERIA.md` |
| نقاش الأمان والكاش والاختبارات والذكاء الصناعي والتكامل والنشر | `docs/01-planning/CROSS_CUTTING_DISCUSSIONS.md` |
| مراجعة تدفقات الأنظمة الحالية كمراجع | `docs/01-planning/EXISTING_WORKFLOW_DISCOVERY.md` |
| معرفة خط أساس حالات الفيزا وحقول التعديل وأنواع التذاكر وإعادة الإرسال | `docs/01-planning/CORE_WORKFLOW_PARITY_BASELINE.md` |
| معرفة كل حقول الفيزا وحالاتها ودورة الإرجاع والرفض والتصحيح ومشاكل المصدر | `docs/01-planning/VISA_WORKFLOW_SPEC.md` |
| معرفة كل حقول الحجوزات والنقل والحسابات والمالية والتصحيح ومشاكل المصدر | `docs/01-planning/RESERVATIONS_WORKFLOW_SPEC.md` |
| جمع معلومات الاستضافة واتخاذ قرار النشر | `docs/01-planning/HOSTING_DISCOVERY.md` |
| تحديد الموظف ورئيس القسم والـOwner | `docs/01-planning/ROLES_PERMISSIONS.md` |
| ترتيب مراحل التنفيذ | `docs/01-planning/ROADMAP.md` |
| تقسيم العمل المستقبلي إلى مهام صغيرة ومعايير قبول واختبارات | `docs/01-planning/INCREMENTAL_DELIVERY_TASKS.md` |
| متابعة الأفكار والمهام المؤجلة | `docs/01-planning/BACKLOG.md` |
| تصميم مكونات النظام وحدوده | `docs/02-architecture/ARCHITECTURE.md` |
| تصميم الجداول والعلاقات | `docs/02-architecture/DATA_MODEL.md` |
| مراجعة الشجرة الجامعة الاعتيادية للمخططات الخمسة | `docs/02-architecture/data-model/00-unified-data-model.md` |
| مراجعة تصور تدفقات المحادثة والتكليفات والتعاميم والملفات الإدارية والتصدير | `docs/02-architecture/data-model/07-workplace-flows.md` |
| مراجعة قاموس جداول المحادثة المقترح وصلاحيات أرشيفها | `docs/02-architecture/data-model/08-internal-chat.md` |
| مراجعة قاموس جداول التكليفات والتعاميم وأسئلتها المفتوحة | `docs/02-architecture/data-model/09-assignments-announcements.md` |
| مراجعة قاموس الملفات الإدارية وإصداراتها وتكامل ONLYOFFICE المقترح | `docs/02-architecture/data-model/10-admin-files.md` |
| مراجعة قاموس التقارير والتصدير والعروض المحفوظة والجدولة | `docs/02-architecture/data-model/11-reporting-exports.md` |
| فتح مخطط النظام التفاعلي بالصناديق والأسهم والتنقل بين الوحدات، مع البحث والعرض الاعتيادي | `docs/02-architecture/data-model/00-unified-data-model.html` |
| مراجعة مخطط الهوية والأقسام والمصادقة التنفيذي | `docs/02-architecture/data-model/01-identity-organization-access.md` |
| فتح شجرة مخطط الهوية والأقسام بصرياً | `docs/02-architecture/data-model/01-identity-organization-access.html` |
| مراجعة مخطط الحجوزات والنقل البري التقني | `docs/02-architecture/data-model/02-reservations-ground-transport.md` |
| فتح شجرة الحجوزات والنقل البري بصرياً | `docs/02-architecture/data-model/02-reservations-ground-transport.html` |
| مراجعة مخطط طلبات الفيزا التقني | `docs/02-architecture/data-model/03-visa-requests.md` |
| فتح شجرة طلبات الفيزا بصرياً | `docs/02-architecture/data-model/03-visa-requests.html` |
| مراجعة مخطط الدوام التقني | `docs/02-architecture/data-model/04-attendance.md` |
| فتح شجرة الدوام بصرياً | `docs/02-architecture/data-model/04-attendance.html` |
| مراجعة مخطط الجداول المشتركة ومنع التكرار والمالية والإشعارات | `docs/02-architecture/data-model/05-shared-services.md` |
| فتح شجرة الجداول المشتركة بصرياً | `docs/02-architecture/data-model/05-shared-services.html` |
| قرار المحرك والسرعة والأمان والنسخ | `docs/02-architecture/DATABASE_STRATEGY.md` |
| توثيق قرار معماري مهم وسببه | `docs/02-architecture/adr/` |
| معرفة ما تغيّر فعلياً | `docs/03-delivery/CHANGELOG.md` |
| تسجيل الاختبارات ونتائج التحقق | `docs/03-delivery/VERIFICATION.md` |

## قاعدة حالات البنود

- `مقترح`: فكرة لم تُعتمد بعد.
- `معتمد`: اتُّفق عليها ويمكن البناء عليها.
- `منفذ`: طُبقت في المشروع.
- `متحقق`: طُبقت واجتازت التحقق المناسب.
