# المخطط التقني — الجداول المشتركة

2026-10-26 S-05-F1 accepted `f0fc0db`: migration53 extends shared finance with exclusive typed ticket/file references and same-ticket links, fair preparation inspection timestamps and the exact reservations finance-alert source. Existing Visa references/constraints remain; rollback refuses ticket finance data and otherwise restores the old Visa shape. MariaDB40310001925 verified the real constraints and all rollback/recreation gates. No ground transport/correction producer or live migration. [Evidence](../../00-context/S05_TICKET_FINANCE.md). Older Visa-only source descriptions below are historical.

2026-10-23 V-FIN2e-a verified eb392c6: migrations42/43 implement shared notification_events/user_notifications storage;42actualMariaDBcases283assertions fourpasses, GeneralCI and alloldgates SUCCESS. Current kind/sourcefinance_delivery_failed/visa; two realDBsessions verify unique contention. Recipient authorization/selection, originaldepartment/matchingattempt/success/alldelivered proof and immutable resolution/read history remain next service obligations. No producer/worker/UI/Push/live change. [Exact evidence/limits](../../00-context/S03_FINANCE_ALERTS.md). Older candidate paragraphs historical.

2026-10-23 V-FIN2e-a storage candidate: migrations42/43 implement notification_events/user_notifications described below, currently finance_delivery_failed/visa only. Codex reviewed Claude's majority implementation and newline guards; actualMariaDB initial/isolated/full still required. Tables do not prove recipient authorization, notification/department matching, successful resolution attempt or all-recipient delivery; these remain the next service's responsibilities. No producer/worker/UI/Push/live changes. [Current contract/evidence](../../00-context/S03_FINANCE_ALERTS.md).

متحقق2026-10-23: تخزين finance_delivery_attempts في migration40 مقبول علىb4d9f0d بعد CI39854574578 وMariaDB39854574711 و68اختباراً/405تحققات ثلاث مرات، بما فيها التزامن والتراجع. العامل والإرسال والإعادة والتتبع والتنبيهات تبقى غير منفذة بهذه البطاقة. حدود سلطة المنفذ وثبات التاريخ النهائي مسؤولية الخدمة القادمة، لا ادعاء قاعدة البيانات وحدها. [النطاق والأدلة والخطوة التالية](../../00-context/S03_FINANCE_DELIVERY.md). وصف المرشح التالي تاريخي.

مرشح محدود2026-10-23: migration40 تضيف finance_delivery_attempts فقط مع اختبارات MariaDB وفحوص التراجع؛ بانتظار القبول الفعلي على CI وفق [V-FIN2a](../../00-context/S03_FINANCE_DELIVERY.md). قيد قاعدة البيانات يمنع محاولتين مفتوحتين للمستلم، لكنه لا يثبت صلاحية المنفذ أو ثبات التاريخ النهائي أو إرسال البريد. العامل والإعادة والتتبع والتنبيهات لم تنفذ بهذه البطاقة؛ لا ترحيل حي.

تحديث متحقق2026-10-22: منتج `FinanceNotifications::approvedChange` منفذ ومقبول على54cb7bd ضمن معاملة اعتماد تعديل الفيزا فقط؛ يثبت نسخة السجل والمستلمين والملفات وملاحظة الموظف والمصدر، ويترك الحالة queued مع موعد محاولة الآن، بلا SMTP أو ادعاء تسليم. القبول الفعلي46اختباراً/1476تحققاً ثلاث مرات على MariaDB39763457272 وفق [بطاقة V-CHG2](../../00-context/S03_VISA_CHANGE_COMMANDS.md). وصف «لا منتج» في الملاحظات التاريخية التالية يخص مرحلة التخزين السابقة؛ العامل والمحاولات والتنبيهات ما زالت غير منفذة.

الحالة: `مسودة T-007 للمراجعة؛ لا migrations ولا قاعدة بيانات فعلية`

آخر تحديث: 2026-09-22

قبول تخزين اللقطات2026-10-22: الجداول الثلاثة36–38 المذكورة في الفقرة التالية مقبولة على3fe9910 وفق MariaDB39757549381 و116اختباراً/704تحققاً ثلاث مرات. وصفها كمرشح قيد التحقق أدناه تاريخي. لا منتج أحداث/عامل تسليم/محاولات منفذة ولا ترحيل حي؛ باقي القاموس هنا تصميمه المعتمد لا إثبات تنفيذه. [الأدلة](../../00-context/S03_VISA_CHANGE_LIFECYCLE.md).

مرشح تنفيذ محدود2026-10-22: جداول finance_notifications/finance_recipients/finance_notification_attachments في migrations36–38 مكتوبة محلياً وقيد التحقق الفعلي على MariaDB؛ ليست بعد قبولاً أو ترحيلاً حياً. المراجع التجارية الفعلية حالياً للفيزا/نسختها فقط، وروابط السابق/البديل ضمن الطلب نفسه. لا منتج أحداث أو عامل أو محاولات تسليم بعد. قيود الملكية/الجاهزية/المستلمين المطلوبين ومنع الروابط الذاتية والدورات وثبات اللقطات تبقى واجبات معاملة المنتج اللاحقة؛ قيود FK وحدها لا تثبتها. [البطاقة والأدلة](../../00-context/S03_VISA_CHANGE_LIFECYCLE.md).

تحديث تنفيذ محدود2026-10-21: إعداد المستلمين `finance_routes` فقط منفذ ومتحقق في V-FIN1a علىec51194 وفق [البطاقة](../../00-context/S03_FINANCE_RECIPIENTS.md). يحفظ نوع الحدث والقسم والعنوان وفترة السريان و`created_by_user_id`/`ended_by_user_id` مع `open_marker` مشتق بدلاً من علم active مكرر؛ المنتهي لا يعاد فتحه أو تغيير عنوانه. باقي جداول المالية واللقطات والمحاولات أدناه ما زالت تصميماً غير منفذ، ولا يعني قبول الإعدادات وجود إرسال أو عامل بريد.

## الغرض والحدود

هذه الدفعة تجمع ما تحتاجه الوحدات الثلاث مرة واحدة: هوية الأمر ومنع تكراره، إخراج العمل للخلفية، بريد المالية ومحاولاته، التنبيه الداخلي لكل مستلم، سجل التدقيق، والإعدادات المؤرخة. تعتمد `users` و`departments` والجلسات من [الهوية](01-identity-organization-access.md). تبقى الفيزا والتذاكر والنقل والدوام مصادر سجلاتها التجارية، ولا تتحول إلى جدول عام من نوع `record_type/record_id` بلا مفاتيح خارجية.

مراجع القرار: D-027 وD-048 وD-050 وD-086 وD-090 وD-145 وD-146 وD-156 وD-185 إلى D-189. [النسخة المرئية](05-shared-services.html) تعرض العلاقات بلغة الإدارة. هذه **أسماء وأعمدة مرشحة** لا اعتماد نهائي للمخطط.

## شجرة العلاقات المختصرة

```mermaid
flowchart LR
  C[أمر مستخدم] --> CA[command_attempts]
  C --> B[طلب فيزا / تذكرة / نقل / حركة دوام]
  B --> A[audit_events]
  B --> O[outbox_events]
  O --> F[finance_notifications]
  F --> R[finance_recipients]
  R --> T[finance_delivery_attempts]
  F --> N[notification_events: فشل مالي]
  N --> U[user_notifications: صف لكل مستلم]
  U --> P[push_subscriptions: جهاز مسموح]
```

`notification_events` ليس بديلاً عن `finance_notifications`: الأول يصف حدثاً **داخل CRM**، والثاني يثبت ما أُرسل أو يجب إرساله **إلى المالية**. القراءة في `user_notifications` لا تغير حالة أي إرسالية.

## نواة الأوامر والتسليم

استثناء التنفيذ المحدود S-02-AUTH4: أضيف مخطط `outbox_events` فقط لنية تحقق بريد أول Owner. حالات النواة `queued/processing/completed/failed/cancelled/unknown`؛ لا عامل أو SMTP في هذه البطاقة، ولا تعني `queued` وصول البريد. `payload_ref` مرجع تحدٍ لا رمز خام أو بريد. بقية جداول هذه الوثيقة ما زالت تصميماً؛ أدلة القبول في مرجع AUTH4 وVERIFICATION.

| الجدول | الحقول المحورية | القيد والمسؤولية |
|---|---|---|
| `command_attempts` | `id`, `actor_user_id`, `command_type`, `scope_key` غير فارغ، `idempotency_key`, `payload_hash`, `state`, `result_kind`, `result_id`, `created_at`, `completed_at` | `UNIQUE(actor_user_id, command_type, scope_key, idempotency_key)`. نفس المفتاح ونفس الحمولة يعيدان النتيجة المحفوظة؛ نفس المفتاح وحمولة مختلفة يرفض. `scope_key` للإنشاء قيمة ثابتة محددة من الخادم، وللتعديل مرجع السجل؛ لا `NULL` يتجاوز الفريدة في MariaDB. لا تحفظ الحمولة الحساسة كاملة. |
| `outbox_events` | `id`, `event_key`, `event_type`, `aggregate_kind`, `aggregate_id`, `payload_ref`, `state`, `available_at`, `locked_until`, `attempt_count`, `last_safe_error_code`, `created_at`, `completed_at` | `UNIQUE(event_key)`. يُكتب حدث الإخراج في معاملة حفظ العمل نفسها؛ يلتقطه عامل مجدول بقفل/مهلة قابلة للاسترداد. هو سجل نية إرسال، لا دليل وصول بريد. لا بيانات مرفقات ثنائية ولا أسرار في الحمولة. |

المعاملة تحفظ السجل التجاري و`command_attempts` وحدث Outbox وسجل التدقيق معاً؛ إن فشلت تتراجع كلها. لا تُجرى مكالمة SMTP داخل المعاملة. إذا فقد المتصفح الرد، يستعلم عن نتيجة الأمر نفسه؛ لا ينشئ طلباً آخر. معالجة Outbox **قد تعمل أكثر من مرة** بعد تعطل العامل، لذا يلزم `event_key` وقيد المستلمين وقفل المحاولة. لا يمكن وعد «وصول بريد مرة واحدة بالضبط» عند نتيجة SMTP مجهولة؛ تُعلّم الحالة `unknown` وتُراجع قبل إعادة محتملة، بدلاً من ادعاء نجاح أو إعادة عمياء.

## بريد المالية — مشترك بين الفيزا والتذاكر والنقل

| الجدول | الحقول المحورية | القيد والمسؤولية |
|---|---|---|
| `finance_routes` | `id`, `department_id`, `event_type`, `email_address`, `active`, `effective_from`, `effective_until`, `changed_by_user_id` | إعداد مستلمي المالية المؤرخ؛ لا يوجد حساب Finance في النسخة الأولى. لا تعيد التغييرات تفسير إشعارات قديمة. تتطلب فترات السريان وعدم الفراغ وقت التسليم تحققاً داخل معاملة وإدارة مخوّلة. |
| `finance_notifications` | `id`, واحد فقط من `visa_request_id`/`air_ticket_id`/`ground_transport_order_id`, `department_id`, `creator_user_id`, `event_type`, `record_version`, `event_key`, `payload_snapshot`, `status`, `next_attempt_at`, `superseded_by_id`, `created_at`, `delivered_at` | `UNIQUE(event_key)` و`CHECK` مرجع تجاري واحد من الثلاثة مع FK حقيقي لكل مرجع، بعد إثبات توافقه على MariaDB 10.11. قسم الإنشاء والمنشئ لقطة من السجل لا يعاد اشتقاقهما من عضوية اليوم. إعادة الإرسال تغيّر محاولات الإشعار نفسه؛ التصحيح التجاري حدث جديد مرتبط بالقديم. |
| `finance_recipients` | `id`, `finance_notification_id`, `email_snapshot`, `delivery_status`, `delivered_at` | لقطة ثابتة للمستلمين وقت الحدث، فريد `(finance_notification_id, email_snapshot)`. لا يعاد إرسال البريد لمن ثبت نجاحه؛ `partial` تعني أن بعض المستلمين فقط نجحوا. |
| `finance_delivery_attempts` | `id`, `finance_recipient_id`, `attempt_number`, `trigger_kind` = `automatic/manual`, `actor_user_id` للوزر اليدوي، `scheduled_at`, `started_at`, `finished_at`, `result`, `safe_error_code` | سجل إضافة فقط؛ فريد `(finance_recipient_id, attempt_number)`. قفل ذري للمستلم/الإرسالية يمنع محاولتين متزامنتين. يظل الخطأ التقني الكامل في سجل خادم محمي لا في واجهة الموظف. |
| `finance_notification_attachments` | `finance_notification_id`, واحد فقط من `visa_attachment_id` أو `reservation_attachment_id`, `filename_snapshot`, `sha256_snapshot` | جدول لقطة واحد وفق D-194. FK حقيقي لكل مرجع و`CHECK` لوجود مرجع مرفق واحد فقط بعد إثبات القيود على MariaDB؛ فريدة لكل زوج إشعار/مرفق من نوعه. يتحقق الخادم داخل معاملة إنشاء الإشعار أن الملف `available` ويتبع السجل التجاري المشار إليه في `finance_notifications`؛ القيد الصفّي وحده لا يثبت تطابق السجلين. لا تُعدل اللقطة بعد الإنشاء. |

مفتاح تخزين الملف لا يُستبدل محتواه بعد ربطه بإشعار مالي. إزالة المرفق من نسخة العمل الحالية منطقية فقط، ويبقى الكائن الفيزيائي في التخزين الخاص ما دامت لقطة إشعار محفوظة تشير إليه؛ وإلا لن تكفي بصمة الملف لإثبات ما أُرسل أو لإعادة إرسال النسخة نفسها. لا تُخزن بايتات الملف في هذه الجداول. عند التصحيح التجاري تُنشأ لقطة جديدة للإشعار الجديد، وعند إعادة الإرسال تُقرأ اللقطة القديمة نفسها. قبل إرسال نسخة معلقة يُعاد التحقق من توافر الملف وسلامته؛ لا يُرسل ملف محجور أو مفقود ويُسجل فشل واضح قابل للمعالجة.

`queued → processing → delivered` هو مسار النجاح؛ الفشل القابل لإعادة المحاولة `retry_wait`، وبعد استنفاد 0/2/10 الافتراضية `failed_attention`. لا يعود السجل التجاري نفسه «فاشلاً»؛ حالة البريد مستقلة عنه. لا تصبح الإرسالية `delivered` حتى ينجح **كل** المستلمين المطلوبين. إعادة الإرسال اليدوية لرئيس القسم ضمن قسم السجل والـOwner استثنائياً فقط؛ الموظف لا يملكها حتى في النقل البري وفق D-186. صلاحية الأمر تُفحص خادمياً وقت الفعل، لا من إظهار زر الواجهة.

## التنبيه الداخلي والقراءة والأجهزة

| الجدول | الحقول المحورية | القيد والمسؤولية |
|---|---|---|
| `notification_events` | `id`, `event_key`, `kind`, `source_module`, `department_id`, `finance_notification_id` اختياري، `state` = `open/resolved`, `occurred_at`, `resolved_at`, `resolved_by_attempt_id` اختياري | فريد `event_key` للحدث الداخلي، وFK إلى إرسالية المالية عند نوع فشلها. حالة الفشل واحدة مشتركة لكل المستلمين؛ `open` يبقى أثناء المحاولة و`resolved` بعد وصول المالية للجميع فقط. لا تستنتج من قراءة الأشخاص. الأحداث غير المالية تستخدم مفاتيح مصدر محددة لكل وحدة، لا رقم سجل حر للترخيص. |
| `user_notifications` | `id`, `notification_event_id`, `recipient_user_id`, `title_key`, `safe_summary`, `target_path`, `priority`, `read_at`, `created_at` | فريد `(notification_event_id, recipient_user_id)`. صف مستقل لكل مستلم حتى لا تخفي قراءة رئيس إشعار بقية الرؤساء أو المنشئ. الرابط يولده الخادم ويُعاد فحص الصلاحية عند فتحه؛ وجود الإشعار لا يمنح وصولاً للسجل. بعد `resolved` يبقى الصف في التاريخ. |
| `push_subscriptions` | `id`, `user_id`, `login_session_id`, `endpoint_ciphertext`, `key_ciphertext`, `status`, `last_success_at`, `last_failure_at`, `created_at`, `revoked_at` | الاشتراك مرتبط بجلسة جهاز مسموح؛ الإبطال/تغيير كلمة المرور يعطله. تُشفّر مادة الاشتراك وتحمى مفاتيح التشفير خارج القاعدة. فشل Push لا يحذف `user_notifications`؛ الصوت مشروط بإذن المتصفح/النظام. |

اختيار مستلمي فشل المالية: رؤساء قسم **السجل الأصلي** النشطون وقت حدوث الفشل، ومنشئ السجل إذا حسابه `active` ولو نُقل؛ لا تنبيه شخصياً للـOwner. إذا كان المنشئ رئيساً بالفعل، تمنع الفريدة إشعاراً ثانياً له. إذا لم يعد حسابه فعالاً، يبقى الإنذار لدى رؤساء القسم. حالة الواجهة «قيد إعادة المحاولة» مع مؤشر خفيف مشتقة من محاولة المالية الفعلية، لا من افتراض نجاح كبسة الزر؛ بعد تحديث الصفحة تعود من الخادم. عند نجاح كل المستلمين يصبح الحدث `resolved` وتعرض الصفوف «تمت المعالجة»، بينما تبقى `read_at` لكل شخص كما هي وفق D-185 إلى D-189.

## التدقيق والإعدادات — لا جدولان بديلان

- `audit_events` معرّف في [دفعة الهوية](01-identity-organization-access.md). نستخدمه نفسه لجميع الوحدات، مع منفذ الفعل ودوره وقسمه وقت الفعل ومعرف السجل والسبب والقديم/الجديد المسموح والنتيجة والوقت ومرجع خطأ آمن. لا تنسخ كل وحدة جدول تدقيق ولا تسجّل كلمة مرور أو توكن أو محتوى مرفق. يُسجل فشل المالية ومحاولات الإعادة والحل بهوية الحدث والمستخدم المنفذ.
- `operational_settings` مرشح لإصدارات الإعدادات بنطاق `company/department/hr`، مع `setting_key`, `scope_id` غير فارغ بقيمة صريحة لنطاق الشركة، `value_json` مضبوط البنية، `effective_from/through`, `changed_by_user_id`, `reason`. الفريدة وفحص التداخل يتبعان `(scope, scope_id, setting_key)`؛ لا تغير نسخة جديدة تفسير قرارات قديمة. سياسة 0/2/10 ومستلمو المالية تدار من جهة الشركة المخولة فقط؛ إعداد البريد مفصول في `finance_routes` لأنه قائمة مستلمين لا قيمة مفردة.

## ما ليس جدولاً مشتركاً واحداً

- **المرفقات:** تبقى `visa_attachments` و`reservation_attachments` بجداول علاقات وفحوص خاصة، مع خدمة تخزين/فحص موحدة. قاعدة البيانات تحتفظ بالمعلومات الوصفية والبصمة والمفتاح الخاص فقط، لا البايتات. لا ندمج أنواع الملفات المختلفة بمرجع `record_type/record_id` بلا FK.
- **المحادثة، التعاميم، التكليفات، الملفات الإدارية، وطلبات تصدير التقارير:** وحدات مستقلة تتعامل مع الهوية والتنبيه والتدقيق المشتركين؛ لا نضغطها في `notification_events` أو جدول مهام عام. للمحادثة [قاموس مرشح](08-internal-chat.md)، وللتكليفات والتعاميم [قاموس مرشح](09-assignments-announcements.md)، وللملفات الإدارية [قاموس مرشح](10-admin-files.md)، وللتقارير والتصدير [قاموس مرشح](11-reporting-exports.md). مصدر [نموذج البيانات](../DATA_MODEL.md) يوثق نطاقها المعتمد، ولا يعني القاموس اعتماد أسماء الجداول النهائية.
- **الدوام:** حركاته وجلساته وتسوياته وتقويمه في [دفعة الدوام](04-attendance.md). تنبيه غياب التسجيل يستخدم مركز الإشعارات المشترك بهوية حدث فريدة، ولا يتحول إلى «حركة دوام» مصطنعة.

## فهارس واختبارات قبول مرشحة

- `command_attempts`: الفريدة أعلاه وفهرس `(actor_user_id, created_at, id)` لاسترجاع نتيجة المحاولة؛ لا `NULL` في نطاق الفريدة.
- `outbox_events`: `(state, available_at, id)` للعامل و`UNIQUE(event_key)`؛ ادعاء العامل مؤقت ويسترد بعد انقطاعه.
- `finance_notifications`: `UNIQUE(event_key)`, `(status, next_attempt_at, id)`, `(department_id, status, created_at, id)` لقائمة المتعثر؛ فهارس مراجع الأعمال الثلاثة بحسب قوائم التفاصيل.
- `finance_recipients`: فريدة لقطة البريد وفهرس `(finance_notification_id, delivery_status)`؛ `finance_delivery_attempts`: `(finance_recipient_id, started_at, id)`.
- `finance_notification_attachments`: فريدة `(finance_notification_id, visa_attachment_id)` وأخرى `(finance_notification_id, reservation_attachment_id)` للنوعين؛ مرجع النوع غير المستخدم `NULL`، ويمنع `CHECK` أن يكون المرجعان فارغين أو موجودين معاً. لا يُعتمد ذلك قبل اختبار قيوده فعلياً.
- `user_notifications`: فريدة الحدث/المستلم وفهرس `(recipient_user_id, read_at, created_at, id)` لصفحة الإشعارات؛ `notification_events`: فريد الحدث وفهرس `(state, department_id, occurred_at, id)` للمتابعة.

وفق D-192، لا توجد مهمة حذف تلقائي لهذه الجداول أو لسجل التدقيق في النسخة الأولى. تعرض القوائم صفحات خادمية وفلاتر زمنية وحالة، وتسترجع حقول البطاقة اللازمة فقط؛ الملخص لا يحمل كل سجل المحاولات. تُختبر أحجام سنة أو أكثر من الحمل المتوقع و`EXPLAIN` للقوائم الأكثر استعمالاً، وتُضبط الفهارس بعد القياس بلا فهرسة عمياء. فشل معيار الأداء يقود إلى تحسين الاستعلام/الفهرس أو فصل القراءة الثقيلة عن الطلب التفاعلي، لا إلى حذف التاريخ. سياسة أرشفة مستقبلية تحتاج موافقة مستقلة.

1. ضغط الإنشاء مرتين أو ضياع الرد يعيد السجل والنتيجة نفسيهما؛ اختلاف الحمولة بالمفتاح نفسه يرفض، ولا يُعاد البريد مرتين بسبب إعادة HTTP.
2. بعد حفظ تذكرة وفشل البريد يبقى رقمها وسجلها، ويظهر `failed_attention` في القائمة والرئيس/المنشئ مع صف تنبيه واحد لكل منهما؛ الـOwner يراه في لوحته بلا إشعار شخصي.
3. موظف نُقل إلى قسم جديد يتلقى فشل سجل أنشأه سابقاً إذا حسابه فعال؛ رؤساء قسم السجل الأصلي يتلقون التنبيه، ورؤساء قسمه الجديد لا يتلقونه تلقائياً. الموظف لا يستطيع تشغيل زر الإعادة عبر API.
4. رئيسان يضغطان إعادة الإرسال معاً؛ تُنفذ محاولة واحدة للمستلمين غير الناجحين فقط. إن نجح بعض البريد وبقي بعضه متعثراً، لا يُغلق الإنذار ولا يُرسل للناجحين مجدداً.
5. قبول أمر الإعادة لا يعرض «تم التسليم»؛ بعد انقطاع الشبكة أو تحديث الصفحة تظهر حالة العامل من الخادم. نجاح الجميع يحول التنبيه نفسه إلى «تمت المعالجة» في تاريخ كل مستلم؛ قراءة أحدهم لا تؤثر في الآخرين.
6. تغيير قائمة مستلمي المالية لا يبدل لقطة إشعار قديم. تصحيح قيمة مالية يولد إشعاراً جديداً ونسخة قبل/بعد، لا يعيد إرسال الحمولة القديمة.
7. فشل Push أو إبطال جهاز لا يحذف إشعار CRM. المستخدم الذي يفتح رابطاً بعد تغيير قسمه يخضع لفحص الصلاحية وقت الفتح، لا يعتمد على وصول التنبيه إليه.
8. إشعار فيزا وتذكرة ونقل يحفظان لقطات الملفات الجاهزة التابعة للسجل نفسه فقط؛ مرفق من سجل آخر أو ملف محجور يرفض. تصحيح السجل مع تغيير ملفه لا يبدل لقطة الإشعار القديم، وإعادة الإرسال تستخدمها، وإزالة المرفق من السجل لا تتلف الملف التاريخي المرجوع إليه.

## مراجعة لازمة قبل اعتماد المخطط

1. **حارس آخر مسؤول:** وفق D-190 لا يُفعّل قسم تشغيلي يرسل للمالية بلا رئيس فعّال، ولا يزال آخر رئيس بإيقاف أو نقل أو تغيير دور؛ ووفق D-191 يلزم قسم HR الفعّال حساب HR مسؤولاً واحداً على الأقل من دون دور رئيس ثانٍ. تختبر المعاملات المتزامنة ومحاولة الالتفاف عبر API؛ وإذا كشف فحص تشغيلي حالة مخالفة بسبب فساد أو تدخل خارجي، يظهر فشل المالية للـOwner في لوحته وتصدر إشارة تشغيلية للإصلاح، من دون اختراع إشعار شخصي يخالف D-185.
2. إثبات `CHECK` وFK الثلاثة للإرسالية على MariaDB 10.11، والتحقق من نتيجة SMTP المجهولة ومسار المصالحة من دون تكرار بريد أو نجاح كاذب.
3. إثبات أداء القوائم والإشعارات واللوحات مع حجم تاريخ متراكم، والتحقق من فهارسها وتكلفة الفرز والعدّ؛ D-192 يمنع الحذف التلقائي في النسخة الأولى، وتحتاج الأرشفة المستقبلية قراراً منفصلاً.
4. إجراء مراجعة Codex داخلية للجداول المشتركة مع الدفعات الأربع. عند التنفيذ، يملك كل مسار ملف مراجعة Claude محدداً وفق D-220؛ لا تشترط مراجعة شاملة مسبقة عند غياب الحساب، وتغلق ملاحظاته المانعة قبل Production. هذه المسودة ليست إذناً لإنشاء migrations أو تثبيت Laravel.
