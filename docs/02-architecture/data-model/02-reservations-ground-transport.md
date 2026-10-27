# المخطط التقني — الحجوزات والنقل البري

2026-10-28 S-07-C1 مقبولe6246c4 على General40583230747/MariaDB40583230838: ground_transport_orders وground_sequences وتهيئتهما55–57، والتحقق/GRD/الحفظالذري الحقيقي.136/1289ثلاث مرات مع الرجوع والإعادة وكل القديم. لا واجهة أو مالية أو مرفقات أو تصحيح أو تذكيرنقلعامل بعد؛ لا نشر. [الدليل والخطوة التالية](../../00-context/S07_GROUND_CREATION.md). التخطيط والترشيحات التالية تاريخية ولا تعني اكتمالالدورة.

2026-10-27 S-07-C1 مرشح قيد التنفيذ: مخطط النقل الداخلي55–57 والتحقق والترقيم والحفظ الذري، دون واجهة أو مرفقات أو مالية أو تذكير عامل. الفقرات التاريخية أدناه تشمل التخطيط وليست إثبات اكتمال. [عقد الحزمة وقبولها](../../00-context/S07_GROUND_CREATION.md).

2026-10-26 S-05-F1 accepted `f0fc0db`: creation finance uses shared notifications/recipients/files with typed real references from53 and frozen ordinary/refund snapshots. The file-readiness inspection marker schedules only genuinely available files; no scanner or staging bypass is added. Real SMTP-boundary/HTTP/schema and full rollback/recreation passed in MariaDB40310001925. Corrections and ground transport remain separate, no live migration. [Evidence](../../00-context/S05_TICKET_FINANCE.md).

قبول2026-10-26: schema52 ومسار الفورم/الملفات مقبولان على `8c35df0` في General40301674381 وMariaDB40301674304، مع كل قيود/بوابات الرجوع والإعادة. لا نشر أو نقل بري عامل أو مالية تشغيلية. [الأدلة والحدود](../../00-context/S04_TICKET_FORM.md). فقرات الترشيح التالية تاريخية وقد حُلّت.

تحديث تنفيذ مرشح2026-10-26 S-04-U2: migration52 يضيف `reservation_attachments` لتذاكر الطيران فقط بمفتاح `air_ticket_id` حقيقي؛ لا علاقةpolymorphic أو FKوهمي للنقل. metadata/المرفقاتpending_scan تحفظ مع التذكرة ضمن منع التكرار، والبايتاتخاصة. scanned_at/available_at لاحقة الاستخدام بحدودتماسك، لاscannerأوتنزيلعامل. General8c35df0ناجح وMariaDBقيدالقبول؛ لاDDLحي. [التفاصيل](../../00-context/S04_TICKET_FORM.md).

تحديث تنفيذ2026-10-26 S-04-C1 مقبول59ccc0c: أضيف تسلسلTKT دائم بتهيئة منفصلة وربط أمر الإنشاء الفريد وFK حقيقي في migrations49..51، وخدمة الحفظ الذرية والتدقيق ومنع التكرار للعادي والريفوند؛ MariaDB40243225170 تحقق34/725ثلاث مرات والرجوع والإعادة الكاملة. ليست واجهة أو ملفات أو مالية تشغيلية أو نشر؛ النقل والتصحيح لاحقان. [عقد الإنشاء وحدوده](../../00-context/S04_TICKET_CREATION.md).

تحديث تنفيذ جزئي2026-10-26: مخطط الموردين والتذاكر وأسطر الأجور مقبول على8dffa33 في migrations000046–48؛ أضيف discriminator ثابت لطريقة الأجور في السطر لضمان أهلية الأب بمفتاح مركب. لا تخزين ربح ولا parent إجباري، وPNR غير فريد. MariaDB CI40240686536 نجحت مع87حالة/725تأكيداً ثلاث مرات والرجوع وإعادة الإنشاء والبوابات السابقة. خدمة الحفظ والنقل والتصحيح والملفات لاحقة؛ لا DB حي أو endpoint حفظ. [العقد والأدلة](../../00-context/S04_RESERVATION_SCHEMA.md). وصف المسودة التاريخي أدناه لا ينفي هذا التنفيذ الجزئي.

الحالة: `مسودة T-007 للمراجعة؛ لا migrations ولا قاعدة بيانات فعلية`

آخر تحديث: 2026-09-21

## النطاق ومصدر الحقيقة

هذه الدفعة تحول [مواصفة التدفق](../../01-planning/RESERVATIONS_WORKFLOW_SPEC.md) والقرارات المعتمدة إلى جداول مرشحة وقيود واختبارات. لا تغير تجربة الموظف أو حالات النظام القديم المعتمدة، ولا تنسخ عيوبه. تعتمد على `users` و`departments` وسجل التدقيق من [دفعة الهوية](01-identity-organization-access.md). تبقى تذكرة الطيران وسجل النقل البري شقيقين ضمن قسم الحجوزات؛ ليست هناك علاقة أصل إلزامية بين تذكرتين، وليس النقل نوع تذكرة.

## شجرة العلاقات

```mermaid
erDiagram
    USERS ||--o{ AIR_TICKETS : creates
    DEPARTMENTS ||--o{ AIR_TICKETS : historical_department
    USERS ||--o{ GROUND_TRANSPORT_ORDERS : creates
    DEPARTMENTS ||--o{ GROUND_TRANSPORT_ORDERS : historical_department
    RESERVATION_SUPPLIERS ||--o{ AIR_TICKETS : supplies
    RESERVATION_SUPPLIERS ||--o{ GROUND_TRANSPORT_ORDERS : supplies
    AIR_TICKETS ||--o{ TICKET_FARE_LINES : optional_breakdown
    AIR_TICKETS ||--o{ RESERVATION_REVISIONS : correction_history
    GROUND_TRANSPORT_ORDERS ||--o{ RESERVATION_REVISIONS : correction_history
    AIR_TICKETS ||--o{ RESERVATION_ATTACHMENTS : files
    GROUND_TRANSPORT_ORDERS ||--o{ RESERVATION_ATTACHMENTS : files
    AIR_TICKETS ||--o{ FINANCE_NOTIFICATIONS : events
    GROUND_TRANSPORT_ORDERS ||--o{ FINANCE_NOTIFICATIONS : events
    FINANCE_NOTIFICATIONS ||--o{ FINANCE_RECIPIENTS : recipient_snapshot
    FINANCE_RECIPIENTS ||--o{ FINANCE_DELIVERY_ATTEMPTS : attempts
```

في جداول التصحيح والمرفقات الخاصة بالحجوزات يحمل السطر `air_ticket_id` **أو** `ground_transport_order_id`، واحداً فقط. نفرض ذلك بـ`CHECK` متوافق مع MariaDB 10.11 وفهرس/مفتاح خارجي لكل عمود. أما إشعارات المالية المشتركة بين الوحدات الثلاث فتضيف مرجع `visa_request_id` أيضاً وتفرض وجود مرجع تجاري **واحد فقط من الثلاثة**؛ التفاصيل في [مخطط الفيزا](03-visa-requests.md). هذا أوضح وأضمن من `record_type + record_id` بلا مفاتيح خارجية. أسماء الجداول والأعمدة مرشحة حتى اعتماد migrations بعد اجتياز إثبات MariaDB ومراجعة البطاقة التنفيذية.

## الجداول الأساسية

| الجدول | الحقول المحورية | العلاقات والضوابط |
|---|---|---|
| `reservation_suppliers` | `id`, `name_ar`, `name_en` عند توفرهما، `normalized_name`, `status`, `created_at` | `normalized_name` فريد؛ إيقاف بدل حذف مورد مستخدم، مع لقطة اسم تاريخية على السجل. تُراجع حقول العرض المطلوبة مع دليل الموردين قبل التنفيذ. |
| `air_tickets` | `id`, `public_id` بصيغة `TKT`, `creator_user_id`, `department_id`, `operation_type`, `payment_status`, `customer_type`, `cash_location`, `agent_rep_name`, `customer_name`, `passenger_name`, `supplier_id`, `supplier_name_snapshot`, `pnr`, `flight_at_utc`, `currency`, `adult_count`, `child_count`, `infant_count`, `fare_mode`, `total_sale_amount`, `total_cost_amount`, `refund_to_customer`, `refund_from_supplier`, `notes`, `version`, تواريخ الإنشاء/الإبطال/الأرشفة وسببها ومنفذها | `public_id` فريد ودائم؛ المنشئ والقسم ثابتان؛ `pnr` ليس فريداً؛ لا `parent_ticket_id` إجباري؛ لا يخزن الربح كرقم مستقل. |
| `ticket_fare_lines` | `id`, `air_ticket_id`, `passenger_category`, `passenger_count_snapshot`, `unit_sale_amount`, `unit_cost_amount`, `line_sale_amount`, `line_cost_amount` | صفر إلى ثلاثة أسطر للفئات `adult/child/infant`، وفريد `(air_ticket_id, passenger_category)`؛ توجد فقط عند إدخال أجور الفرد. لا تُختلق أجور فرد من الإجمالي. |
| `ground_transport_orders` | `id`, `public_id` بصيغة `GRD`, `creator_user_id`, `department_id`, حقول الدفع والعميل والمورد والعملة المشتركة، `passenger_name`, `origin_location`, `destination_location`, `trip_at_utc`, `reminder_offset_hours`, `total_sale_amount`, `total_cost_amount`, `notes`, `version`, تواريخ الإبطال/الأرشفة وأسبابها | لا `arrival_confirmed`؛ يظل تذكير الرحلة مستقلاً عن بريد المالية؛ تاريخ ووقت الرحلة مطلوبان. |
| `reservation_revisions` | `id`, أحد مرجعي التذكرة/النقل، `version_before`, `version_after`, `before_snapshot`, `after_snapshot`, `changed_fields`, `reason`, `actor_user_id`, `created_at` | إضافة فقط، وسبب وفرق فعلي إلزاميان؛ لا تسمح النسخة بتعديل `public_id` أو المنشئ أو قسم الإنشاء. يحجب العرض بحسب الدور، ولا يضع أسراراً أو محتوى مرفقات في JSON. |
| `reservation_attachments` | `id`, أحد مرجعي التذكرة/النقل، `storage_key`, `original_name`, `safe_name`, `mime_type`, `size_bytes`, `sha256`, `scan_status`, `uploaded_by_user_id`, `available_at`, `removed_at/by` | الملف خارج Web Root، والقاعدة تحفظ وصفه فقط. حالات `pending_scan/available/quarantined/removed`. العدد الفعال ≤10 لكل سجل، الحجم ≤10MB، والأنواع JPG/JPEG/PNG/WEBP/PDF. النقل مرفقاته اختيارية، والتذكرة تتطلب واحداً جاهزاً على الأقل قبل إطلاق المالية. |

`fare_mode` يميز `total_only` و`per_category`. عند `total_only` لا توجد أسطر تفصيل، وعند `per_category` تتطابق الأعداد والإجماليات مع الأسطر. في الاسترداد لا تظهر أسطر بيع/تكلفة عادية. يحتفظ `flight_at_utc` و`trip_at_utc` باللحظة الدقيقة؛ الإدخال والعرض بتوقيت دمشق. النتيجة المالية مشتقة: العادي `sale - cost`، والاسترداد `supplier_refund - customer_refund`، والنقل `sale - cost`.

## قواعد تحقق لا يجوز تركها للواجهة

1. `operation_type` إحدى `issued/change/split/full_refund/partial_refund`؛ نوع العملية ليس حالة دورة حياة. كل عملية تذكرة مستقلة، وPNR قابل للتكرار.
2. الدفع `cash_payment` أو `installment`، ونوع العميل `cash_customer` أو `agent_representative` محور منفصل. عند النقد يلزم `cash_location` من سوريا/أربيل/الإمارات، وعند الوكيل يلزم اسمه. اسم العميل يبقى بمعناه الصريح ولا يُستبدل تلقائياً باسم الوكيل.
3. العملات المضبوطة `USD/AED/JOD/SYP/IQD`؛ لا تحويل ولا جمع عابر للعملات، ولا تغيير تلقائي للمبلغ عند تبديل رمز العملة. لا يمنع الإدخال لمجرد أن العملة المختارة غير متوقعة تشغيلياً؛ تبقى المراجعة المالية واضحة.
4. للعمليات العادية البيع والتكلفة غير سالبين، وحقول الاسترداد صفر. للاسترداد حقلا المعاد للعميل والمرتجع من المورد غير سالبين، والبيع والتكلفة صفر. تفرض القاعدة `CHECK` والطبقة الخادمية هذين الفرعين. تسمح نتيجة سالبة مع تحذير وتأكيد مدقق، ولا تغير الحساب.
5. أعداد الركاب غير سالبة ومجموعها ≥1؛ `passenger_name` نص واحد كما أدخل، لا تفكيك افتراضي إلى سجلات أشخاص. `origin_location` و`destination_location` غير فارغين ومختلفان بعد التطبيع في النقل.
6. المورد مرجع `supplier_id` فعال وقت الإنشاء مع لقطة اسمه. لا اعتماد على `supplier_name` حر كمفتاح بديل. حد النصوص، التطبيع، والقيود الرقمية الدقيقة تُختبر قبل migrations؛ لا يُخترع حد قد يحجب بيانات صالحة من النظام القديم.
7. لا حذف نهائياً للسجلات أو المرفقات. الإبطال والأرشفة منفصلان ومسببان، والتصحيح محصور برئيس قسم الحجوزات أو Owner استثنائي، مع مقارنة نسخة ذرية `version` حتى لا تكتب إدارة فوق أخرى.
8. الوصول: المنشئ يرى سجلاته، رئيس القسم يرى سجلات قسم الحجوزات التاريخي، والـOwner يرى الكل. الموظف لا يصحح بعد الحفظ. رئيس القسم يستطيع إنشاء تذكرة/نقل بصفته المنشئ. المالية مستلم بريد لا حساب دخول في النسخة الأولى.

## إشعارات المالية والتذكير

| الجدول | الحقول المحورية | القاعدة |
|---|---|---|
| `finance_notifications` و`finance_recipients` و`finance_delivery_attempts` | التعريف الوحيد للأعمدة والمفاتيح والقيود في [الجداول المشتركة](05-shared-services.md). | تعرض هنا علاقة الحجوزات والنقل بالمالية فقط؛ لا تُنشأ نسخة أخرى من هذه الجداول. التصحيح حدث جديد، وإعادة المحاولة على الحدث نفسه، ونجاح مستلم لا يعاد إرساله. |
| `ground_trip_reminders` | `id`, `ground_transport_order_id`, `trip_at_snapshot`, `offset_hours`, `due_at`, `sent_at`, `status`, `event_key` | 12 أو 24 ساعة قبل الرحلة حسب الإعداد المعتمد؛ فريد لكل سجل/نسخة/موعد، ويعاد احتسابه مدققاً إذا صُحح وقت الرحلة. لا يعتمد على حالة بريد المالية. |

المالية تتلقى إشعاراً مباشراً بعد حفظ التذكرة أو النقل، لا بعد موافقة الرئيس. فشل البريد لا يلغي السجل. حالة `delivered/partial/failed_attention` تخص التسليم فقط ولا تتحول إلى «حالة تذكرة». زر إعادة الإرسال يرسل إلى المستلمين غير الناجحين على **الإشعار نفسه** ويبيّن في العنوان أنها إعادة إرسال؛ لا ينشئ سجل عمل جديداً. تصحيح مالي ينشئ إشعاراً جديداً مع مقارنة قبل/بعد. إعادة الإرسال اليدوية لرئيس القسم ضمن قسمه وللـOwner استثنائياً، ولا يملكها الموظف حتى إذا أنشأ النقل وفق D-186؛ يصله تنبيه الفشل وفق D-185. يربط جدول `finance_notification_attachments` المشترك الإشعار بملف التذكرة أو النقل عبر `reservation_attachment_id`، ويحفظ اسمه وبصمته كما في D-194؛ لا تتبدل اللقطة إذا صُحح السجل لاحقاً.

## المعاملات والعمليات الذرية

- **إنشاء تذكرة/نقل:** يتحقق الخادم من مفتاح المحاولة وبصمة الحمولة، ثم يحفظ السجل ومعرفه العام والمرفقات الواصفة والأجور الاختيارية وسجل التدقيق وحدث Outbox في معاملة واحدة. التكرار بنفس المفتاح والحمولة يعيد النتيجة القديمة؛ المحتوى المختلف خطأ واضح. إذا كان الفحص غير مكتمل تبقى جاهزية الإحالة معلقة ولا يُرسل ملف محجور.
- **تصحيح:** يقفل السجل/يتحقق من `version`، يحفظ الصورة قبل/بعد وسبباً ومدققاً ونسخة جديدة، ويكتب حدث المالية المناسب ضمن المعاملة. لا تضيع نسخة التصحيح عند فشل البريد اللاحق.
- **إعادة الإرسال:** لا تمس سجل التذكرة/النقل ولا تنشئ `finance_notifications` جديداً. تقفل المستلمين المتعثرين وتسجل محاولة جديدة فقط. تعالج إعادة المحاولة بعد انقطاع الشبكة دون مضاعفة البريد قدر الإمكان بهوية الحدث؛ يظل التسليم البريدي الخارجي بحاجة مصالحة عند حالة نتيجة مجهولة.
- **التذكير:** عمل مجدول مستقل بمفتاح حدث؛ لا ينشئ تذكيراً مكرراً عند تشغيل العامل مرتين، ولا يمنع تعثر المالية تذكير الرحلة.

## الفهارس المبنية على الاستعلامات

- `UNIQUE(public_id)` لكل من التذاكر والنقل، و`UNIQUE(event_key)` للمالية والتذكير؛ تعريف مفتاح الأوامر المشترك ونطاقه في [الجداول المشتركة](05-shared-services.md)، ولا تُنشأ فريدة بديلة بثلاثة أعمدة.
- `(creator_user_id, created_at, id)` و`(department_id, created_at, id)` لقوائم الموظف والرئيس مع Pagination وترتيب ثابت.
- `(department_id, operation_type, created_at, id)` لفصل الإصدار/التعديل/التقسيم عن الاسترداد، و`(pnr, created_at, id)` للبحث غير الفريد.
- `(supplier_id, created_at)` و`(flight_at_utc, id)` للتقارير والرحلات؛ وفي النقل `(trip_at_utc, id)` و`(department_id, created_at, id)`.
- فهرس Outbox العامل في [الجداول المشتركة](05-shared-services.md) على `(state, available_at, id)`، و`(status, due_at, id)` لتذكيرات النقل. لا يفهرس كل حقل افتراضياً؛ يقاس أثر الفهارس بعد وجود استعلامات حقيقية.

## اختبارات قبول قبل اعتماد المخطط

1. كبستان متزامنتان أو ضياع رد الإنشاء ينتجان `TKT/GRD` واحداً وحدث مالية واحداً؛ إعادة المفتاح بحمولة مختلفة تُرفض.
2. إصدار أو تعديل أو تقسيم له حقول البيع والتكلفة فقط؛ استرداد كامل/جزئي له حقول المرتجع فقط، والنتيجة سالبة/صفر/موجبة صحيحة.
3. تذكرة متعددة الركاب تعرض الأعداد وأجور الفرد إذا أُدخلت، ولا تولدها إذا كان الإدخال إجمالياً.
4. تذكرتان لهما PNR واحد مسموحتان، ولا يربط النظام الاسترداد بتذكرة سابقة قسراً.
5. فشل رفع/فحص مرفق لا يطلق بريد مالية يحتوي ملفاً غير متاح، ولا يختفي السجل المحفوظ أو يظهر نجاحاً كاذباً.
6. تصحيحان متزامنان: واحد ينجح والثاني يرى تعارض النسخة؛ التاريخ والمال لا يفقدان، والتصحيح المرفوض بلا فرق لا ينتج إشعاراً.
7. تعثر مستلم واحد يعيد الإرسال له وحده مع بقاء نجاح الآخرين؛ لا يولد تذكرة ولا حدثاً جديداً، ويظهر التنبيه للرئيس.
8. تغيير قسم المنشئ لاحقاً لا ينقل السجل أو مجموع القسم تاريخياً؛ إيقاف المورد لا يغيّر اسمه التاريخي.
9. تصحيح وقت النقل يعيد جدولة التذكير دون ازدواج، والتذكير يصل ولو تعثر بريد المالية.
10. قوائم الموظف والرئيس والـOwner والتصدير تستخدم الفلترة نفسها، تفصل العملات، ولا تسرب قسم موظف آخر؛ اختبارات الشاشات تستخدم Pagination افتراضي 25.

## نقاط مراجعة قبل migrations

- حسم تفاصيل الحد الأعلى لأعداد الركاب وطول النصوص بعد مقارنة بيانات فعلية آمنة؛ لا نضع قيماً اعتباطية الآن.
- اختبار قيود `CHECK` ومفاتيح `NULL` المزدوجة وفهارسها على MariaDB 10.11 في Staging؛ تراجع البطاقة داخلياً أولاً، ثم يراجع Claude مرجعها المحدد عند توفره وفق D-219 وD-220.
- التحقق من آلية لقطة المرفقات في إشعار المالية ومسار الملفات المحجورة والفشل/الاستئناف قبل قفل التصميم.
- بوابة ما قبل التنفيذ ما زالت مغلقة؛ هذه مسودة تخطيط وليست تفويضاً لتثبيت Laravel أو إنشاء قاعدة.
