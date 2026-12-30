# نموذج البيانات

## RES-B2-30 | 2026-12-30

Migration 000097 adds two columns to `reservation_attachments`:

- `storage_backend`: ascii, `local` or `b2`, default `local`, checked.
- `purged_at`: nullable DATETIME(6), not before `created_at`, with index `(purged_at, created_at, id)`.

It is additive with no backfill, and existing rows read as `local`. It can be resumed if interrupted. Rollback is refused once any row is `b2` or purged. [Card](../00-context/RES_B2_30_STORAGE.md).

The follow-up adds to the same migration:

- `offload_pending_at`: nullable, only on local unpurged rows, with index `(offload_pending_at, id)`.
- Table `reservation_storage_state`: one row `id = 1`, created on first use, holding the capacity level 0-3, usage bytes, measured time, the circuit's open-until time, and the `incident_open` and `warned` flags.
- `notification_events`: the kind check now allows `reservation_storage_incident`, `_warning` and `_recovered` (source `reservations`), and the department check requires those kinds to have no department.

Rollback is also refused when a pending row or a storage alert exists.

## FIN-V5-29 | 2026-12-29

Migration 000096 adds `finance_workbooks` (owner, department, title, source format, revision, private content key with size and SHA-256, sheet count, active sheet, import notes, macro flag), `finance_workbook_report_picks` (draft choice per department daily report and workbook) and `finance_workbook_report_copies` (one frozen copy per report and workbook: revision, saved time, title, own content key, size, SHA-256). Additive, seeds nothing, no existing table changes, refuses rollback once any table holds rows. Contents live in `storage/app/finance-workbooks-private`, not the database. [Card](../00-context/FIN_V5_29_WORKSPACE.md).

## RES-PAY-28 | 2026-12-29

Migration 000095 adds nullable ascii_bin cash_method and cash_channel to air_tickets and ground_transport_orders, extends payment_status checks for on_account and checks location, method and channel. No backfill. Each table uses a separate ALTER. Pause writes, back up and verify both tables before enabling new forms. Down refuses any recorded method, channel or on-account row. Do not roll back to an old writer with new data.

### CRM-V5-22 — 2026-12-22

Migration 000093 adds argo_reports (unique form key, optional ticket_id, status submitted, under_review, escalated or resolved), argo_report_attachments and argo_report_messages (reply, note or solution), and notification_events.argo_report_id with its kind checks. Migration 000094 adds report_recipients (active, disabled or removed; a generated marker keeps one listed row per address) and report_copies (one per recipient and report, exactly one source, with its own delivery state). Both are additive, seed nothing and refuse rollback once their tables hold history.

### ARGO-SPACE-2 — 2026-12-18

Migration 000092 adds six tables without touching existing ones. argo_clients holds the 22 original fields: option values stored as the original text, external_id and agency_code separately unique, branch and optional team of migration 091, owner_name text apart from assigned_user_id, parent_id, five dates with first issue not after last, and a manual activity_status. Also argo_client_notes, argo_client_followups (one client, due date, done_at, results), argo_client_metrics (one row per client and month), argo_client_events, and argo_daily_tasks (unique per day, assignee, department, branch and template item, with a blocked task requiring notes). All foreign keys RESTRICT, version columns guard edits, and rollback refuses any row. No seed or import. See ARGO-SPACE-2 in DECISIONS.

### ARGO-SPACE-1 — 2026-12-18

Migration 000091 adds argo_branches, argo_teams, argo_roles, argo_grants and argo_access_changes. No seeds or legacy imports. Apply before enabling the new shell. Rollback refuses any nonempty table, including history. Keep the schema on application rollback after first use.

### CAL-MEET-GUESTS — 2026-12-16

يضيف 000090 الحقل google_meet_events.external_guests_encrypted من نوع TEXT اختياري. NULL للاجتماعات دون إدارة ضيوف، وتشفير مصفوفة فارغة عند حذف آخر ضيف لمزامنة الإزالة. لا تُنسخ العناوين إلى سجل مراجعات التقويم. يُرفض إسقاط الحقل عند وجود قيم.


2026-12-14 — ARGO-INCIDENT-TICKETS مرشح، غير مطبق على أي قاعدة حية: الترحيل 089 يضيف ستة جداول (D-288). `argo_tickets`: مرجع `ARG-` عشوائي فريد، القسم، العنوان والوصف (≤10000)، الحالة (`open`/`under_review`/`closed` مع `closed_at` متلازم)، المُبلّغ و`(submitted_by_user_id, idempotency_key)` فريد، ومن غيّر الحالة ومتى. `argo_ticket_attachments`: موضع 1..10 ومفتاح تخزين فريد ونوع وحجم (≤10MB) وSHA-256 واسم أصلي منقّى. `argo_ticket_deliveries` (صف لكل بلاغ): المُرسل، ولقطة المرسل والمستلمين وMessage-ID ومفتاح/حجم/SHA-256 بايتات الرسالة معاً أو لا شيء، وحالة SMTP (`pending`/`sending`/`accepted`/`failed`/`unknown`) وحالة النسخة (لا وجود لها قبل `accepted`؛ `pending`/`saving`/`saved`/`failed`/`unknown`) ولكل منهما محاولات وأوقات وخطأ آمن. `argo_recipients`: فترات سريان على نمط `finance_routes` بعنوان مفتوح فريد. `argo_mailboxes`: صف لكل مستخدم بالعنوان والسر المشفر فقط. `argo_reminder_days`: مفتاح `(user_id, reminder_date)`. 11 مفتاحاً أجنبياً RESTRICT و16 قيد CHECK، ورفض التراجع عند وجود أي صف. [البطاقة](../00-context/ARGO_INCIDENT_TICKETS.md).

2026-12-08 — DEPARTMENT-DAILY-REPORTS مرشح، غير مطبق على أي قاعدة حية: الترحيل 088 يضيف `department_daily_reports` (D-287): صف واحد لكل `(department_id, report_date)` فريد؛ `status` بين `draft` و`submitted`؛ العنوان والملخص (≤10000) والعقبات (≤5000) و`lock_version`؛ المنشئ وآخر محرر والمرسل و`submitted_at`؛ عند الإرسال فقط `payload_json` وSHA-256 ومفتاح/حجم/SHA-256 ملف Word إلزامياً وملف Excel معاً أو لا شيء؛ حالة البريد (`pending`/`sending`/`delivered`/`failed`/`unknown`) و`delivery_attempts` والمستلم وأوقات المحاولة وخطأ آمن. قيود CHECK تمنع مسودة تحمل حمولة أو بريداً وتقريراً مرسلاً بلا ملخص أو ملف، وخمسة مفاتيح أجنبية RESTRICT، ورفض التراجع عند وجود أي صف. التفاصيل في [البطاقة](../00-context/DEPARTMENT_DAILY_REPORTS.md).

2026-12-07 — FIN-ANNUAL-WORKBOOK مرشح، غير مطبق على أي قاعدة حية: الترحيل 087 يضيف `finance_annual_templates` (السنة 2000–2999، `effective_from` داخل السنة نفسها، مفتاح تخزين فريد والاسم والحجم وSHA-256، `day_sheet` و`day_row` لصف 1 يناير، `metric_cells_json` و`metrics_approved_at` معاً أو لا شيء)، و`finance_annual_workbooks` (`business_year` فريد، القسم، `department_file_id` فريد، القالب، من بدأه)، و`finance_annual_days` (`business_date` فريد، المصنف، من فتحه ومتى، والتسليم: `submitted_version_id` و`submitted_by_user_id` و`submitted_at` و`submitted_values_json` معاً أو لا شيء وبعد الفتح)، و`finance_annual_day_metrics` (فريد لكل يوم وإصدار وعقد قراءة، ونتيجة `values` أو `unavailable` بسبب). كل المفاتيح الأجنبية `RESTRICT`، والتراجع يرفض الجداول المأهولة. الحفظ والإصدارات والجلسات تبقى في جداول الملفات الإدارية. [البطاقة](../00-context/FIN_ANNUAL_WORKBOOK.md).

2026-12-05 — FIN-DAILY-REPORT مرشح، غير مطبق على أي قاعدة حية: الترحيل 086 يضيف `finance_daily_report_templates` (مفتاح تخزين فريد على قرص الملفات الإدارية الخاص، الاسم والحجم وSHA-256، `metric_cells_json` و`metrics_approved_at` معاً أو لا شيء)، و`finance_daily_reports` (`business_date` فريد، القسم، `department_file_id` فريد يربط المصنف بملفه الإداري، القالب، من بدأه؛ FK مقيدة)، و`finance_daily_report_metrics` (فريد على `department_file_version_id, contract_version`، `outcome` = `values` مع JSON صالح أو `unavailable` مع سبب). الإصدارات وجلسات التحرير تبقى في جداول 076 دون تغيير. التراجع يرفض أي جدول مأهول. [البطاقة](../00-context/FIN_DAILY_REPORT.md).

2026-11-22 — CAL-GOOGLE-MEET مرشح، غير مطبق على أي قاعدة حية: الترحيل 080 يضيف `meeting` إلى `chk_calendar_events_label`، و`google_meet_connections` (صف واحد `id=1`، معرف Google والعنوان والنطاقات وrefresh token مشفر، FK مقيد للأونر الرابط، `reauth_required_at`)، و`google_meet_events` (مفتاحه `calendar_event_id` بـFK مقيد، `google_event_id` فريد، النسختان المطلوبة والمتزامنة، الحالة pending/synced/failed، رابط Meet بقيد الشكل الرسمي، المحاولات والخطأ والموعد التالي وclaim). الرجوع يرفض أي صف أو موعد `meeting` قبل DDL. [البطاقة](../00-context/CAL_GOOGLE_MEET.md).

2026-11-20 — FIN-REPORTS مرشح، غير مطبق على أي قاعدة حية: الترحيل 077 يضيف `finance_reports` (نوع daily/weekly/monthly، `period_start`/`period_end` من نوع DATE بقيد يفرض يوماً أو أسبوعاً يبدأ السبت بسبعة أيام أو شهراً كاملاً، القسم والرافع ودوره، مفتاح تخزين فريد، الاسم الآمن، النوع من قائمة D-210، الحجم ≤10MB، SHA-256، `created_at`). لا عمود BLOB ولا صفوف للمجلدات؛ البايتات في `daily/` و`weekly/` و`monthly/` على القرص الخاص. التراجع يرفض الجدول المأهول. [البطاقة](../00-context/FIN_REPORTS.md).

2026-11-19 — FIN-WORKSPACE مرشح، غير مطبق على أي قاعدة حية: الترحيل 075 يضيف `finance_inbox_reads (user_id, finance_notification_id, read_at)` بمفتاح أساسي مركب وFK مقيدة؛ لا تغيير على `finance_notifications`. الترحيل 076 يضيف `department_file_folders` (قسم، مالك، أب اختياري بمفتاح مركب على القسم والمالك، اسم فريد ضمن الأب)، و`department_files` (في مجلد مالكه بمفتاح مركب، `current_version_id` لإصدار من الملف نفسه)، و`department_file_versions` (رقم متزايد، مصدر upload/blank/onlyoffice، مفتاح تخزين وSHA-256 وحجم ≤10MB ونوع من قائمة D-210، وزوج `scan_status`/`scanned_at`، وإصدار واحد لكل جلسة محرر)، و`department_file_edit_sessions` (مفتاح مستند فريد، جلسة فعالة واحدة لكل ملف بعمود مولد). كل تراجع يرفض الجداول المأهولة. [البطاقة](../00-context/FIN_WORKSPACE.md).

2026-11-17 — TKT-PDF-INTAKE مرشح، غير مطبق على أي قاعدة حية: الترحيل 074 يضيف إلى `air_tickets` العمود `booking_reference VARCHAR(50) NULL` بعد `pnr`، مع الفهرس `air_tickets_booking_reference_created_index (booking_reference, created_at, id)` والقيد `chk_air_tickets_booking_reference` (NULL أو نص غير فارغ). ليس فريداً ولا backfill؛ التراجع يرفض وجود قيمة في التذاكر أو في لقطات `reservation_revisions`. [البطاقة](../00-context/TKT_PDF_INTAKE.md).

2026-11-13 — S15-VISA-FIN/VR1 مرشح: يضيف ترحيل073 إلى `visa_requests` الحقلين nullable `refund_to_customer` و`refund_from_supplier` من نوع DECIMAL(18,3). إما كلاهما NULL، أو كلاهما غير سالبين عند `rejected` فقط. الإبقاء على NULL في الرفض التاريخي يعني «غير مسجل» ولا يعاد ملؤه. لقطة النسخة المعتمدة الجديدة تحتفظ بالقيمتين بجوار البيع والتكلفة الأصليين؛ نتيجة الاسترداد مشتقة من المورد ناقص العميل. `down` يرفض فقد قيمة حالية أو قيمة معتمدة في نسخة تاريخية. القبول النهائي للمخطط معلق على MariaDB CI.

2026-11-04 — مرشح ATT6-INTEGRATION: migration000071 تضيف attendance_export_requests وattendance_export_files. الطلب مرتبط بالطالب والدور والقسم وأمره، ويحفظ الفترة والصيغة واللغة والمطالبة المؤقتة والمحاولات والحالة ووقت القراءة والانتهاء. كل محاولة لها مفتاح ملف خاص؛ ملف منشور واحد لكل طلب، وصيغته مرتبطة بالأصل بمفتاح مركب. إشعارات التصدير لها مرجع مستقل في notification_events مربوط بقسم الطالب الفعلي مع حفظ قيود الأنواع السابقة. down يرفض التاريخ قبل أيDDL. المتوقع71ترحيلاً/67جدول تطبيق؛ لا اعتمادMariaDBبعد. هذا نطاق التصدير اليدوي فقط، لا اعتماد لبقية مسودة التقارير أو تسويات الفترات المقفلة. [العقد](../00-context/ATT6_MANUAL_EXPORT_CONTRACT.md).

2026-11-02 — مرشح ATT3 بترحيل68، غير متحقق على MariaDB بعد: `attendance_calendar_exceptions` يحفظ النوع ونطاق الاستثناء وتاريخي الدوام الشاملين والسبب والمنشئ وأمر الإنشاء، مع حقائق إلغاء مترابطة لا تمحو الأصل. `attendance_exception_departments` و`attendance_exception_users` تربطان الأهداف بمفاتيح فعلية؛ FK مركب `(exception_id, scope)` يمنع رابطاً لا يوافق نطاق أصله. الأمر والتدقيق في معاملة HR الحالية مع منع التكرار. `down` يرفض أي تاريخ معبأ قبل DDL؛ لا تتغير جداول الجلسات أو الحركات. المتوقع68 ترحيلاً/60 جدول تطبيق (61 مع migrations). الاستثناء ليس موعد تقويم ولا إجازة؛ الأهلية التاريخية للأيام الفارغة واحتساب الاستثناء في التقرير لم يربطا بهذه الدفعة. [المراجعة](../00-context/S12_PARALLEL_REVIEW.md).

2026-11-01 — ATT1a قيد التحقق: الترحيل الجديد65 يضيف attendance_events الأصلية وattendance_sessions بمراجع مركبة تحفظ المستخدم والقسم التاريخي ويوم الدوام ونوع الجلسة. قيد فريد مولد يمنع جلستين مفتوحتين للمستخدم؛ ليس بديلاً عن قفل الأوامر وفحص تداخل الفترات. لا ساعات مخزنة، ولا تعديلات HR بعد. يصبح العدد المخطط 65 ترحيلاً/55 جدول تطبيق عند اجتياز MariaDB الفعلي، لا من التخطي المحلي. تفاصيل النطاق وحدود امتداد التسويات في S12_ATTENDANCE.md وCLAUDE_S12_ATT1A_REVIEW.md ضمن docs/00-context.

CAL2 migration64 متحقق فعلياً على505dcd7، MariaDB41237318668 SUCCESS95خطوة:64ترحيلاً/53جدول تطبيق، FK/unique/CHECK القديمة والجديدة، rollback64 منفرداً والرجوع الكامل والإعادة. لا DDLحي؛ down يرفض بيانات التقويم المعبأة قبلDDL. وصف «غير متحقق» أدناه تاريخي. [الدليل](../00-context/S12_CALENDAR.md).

CAL2 مرشح غير متحقق بقاعدة بيانات بعد: migration64 يوسع notification_events بمرجع calendar_event_revision_id اختياري وunique(reference, kind) وFK RESTRICT. نوعا calendar_event وcalendar_scope_removed من source_module=calendar فقط، state=open وdepartment_id=NULL؛ جميع الأنواع السابقة تبقى ملزمة بقسمها. القراءة في user_notifications.read_at شخصية ولا تحل الحدث المشترك. down يرفض وجود إشعارات تقويم قبل DDL. يبقى عدد جداول التطبيق53؛ العدد المخطط64 ترحيلاً، دون ترحيل حي. التفاصيل والأدلة في S12_CALENDAR.md.

CAL1b migration63 متحقق فعلياً علىcfd17da/MariaDB41230427180 بجميع94خطوة، تشمل rollback63 المنفرد و62+63 وإعادة المخطط كاملاً.4جداول تقويم/12FK،53جدول تطبيق/63ترحيلاً؛ لاDDLحي. وصف المرشح أدناه تاريخي لناحية انتظار القبول. [الدليل](../00-context/S12_CALENDAR.md).

2026-10-31 CAL1b مرشح migration63: يضيف calendar_events.audience_department_id مع FK RESTRICT وbackfill للأحداث المنشورة من رئيس القسم، وقيود NULL-safe تفصل أصل النشر الثابت عن حد الجمهور الحالي. توسعة Owner لا تغير owner_department_id أو creator؛ down يرفض البيانات قبل التغيير. migration62 لم يتغير؛4جداول تقويم/12FK،53جدول تطبيق/63ترحيلاً. قبول MariaDB معلق، ولا DDL حي. [العقد](../00-context/S12_CALENDAR.md).

2026-10-31 مرشحmigration62 يضيف فقط جداول التقويم الأربعة: `calendar_events` للموعد الحالي مع مالكه ونطاقه وتوقيته ونسخته وأمر إنشائه، وجدولي `calendar_event_departments` و`calendar_event_users` لأهداف الرؤية بمفاتيح مركبة، و`calendar_event_revisions` للمحتوى المثبت وهوية الفاعل والأمر لكل نسخة. أحداث التقويم مستقلة تماماً عن استثناءات الدوام؛11مرجعاًFKمقيداً بلاcascades، وrollbackيرفضالجداولالمأهولة. الأوامر الحالية إنشاء/قراءةفقط؛ أعمدةالإلغاء/التحديثليستإثباتتنفيذأوامرها. ينتظرMariaDBقبلالقبولولاDDLحي. [العقدوالتحقق](../00-context/S12_CALENDAR.md).

2026-10-28 migration61 لتخويل ملفات التذاكر مقبولة على08c65b6: MariaDB40761237756/job123073415688 كل85خطوة ناجحة، تشمل القيود والرجوع المعزول والرجوع الكامل وإعادة61 دون تخطي البوابات السابقة. لاDDLحي؛ C2تصحيحGroundغيرمضمن. [الدليل](../00-context/S07_TICKET_STAGING_FILES.md). وصف الترشيح التالي تاريخي.

2026-10-28 مرشح migration61 الخاص بالتذاكر: `ticket_attachment_test_releases` يحفظ تخويل ملف تجريبي واحد بواسطة الرئيس، مع `reservation_attachment_id` فريد و`air_ticket_id` و`sha256_snapshot` و`released_by_user_id` و`released_at`. مرجع مركب حقيقي إلى `reservation_attachments(air_ticket_id,id)` يمنع ملف تذكرة أخرى أو Ground، ومرجع المنفذ إلىusers وقيدSHA256. لا تعديل scan_status أو نتيجة ماسح، والـdown يرفض الجدول المعبأ قبلDDL. قيد قبولMariaDB والرجوع/الإعادة؛ لاDDLحي. ليس migration تصحيحGroundالمؤجل. [العقد](../00-context/S07_TICKET_STAGING_FILES.md).

2026-10-28 migrations59/60 مقبولةعلى26cf8fb: MariaDB40675265785/job122771933583 SUCCESS بكل83خطوة؛ الرجوع60→59 وإعادته63/1922، و60→58 وإعادته53/1488، ثم الرجوعالكاملوإعادة60 معكلالقديم. مخططالتذكيروالمتابعةومراجعFKالحقيقية ورفضالرجوعالمعبأ والحدالتاريخيUTC متحققة؛ لاDDLحي. [الدليل](../00-context/S07_GROUND_REMINDERS.md). وصفالترشيحالتالي تاريخي.

2026-10-28 S-07-R1 candidate: migrations59/60 تضيف ground_trip_reminders بمرجع الطلب الحقيقي ونسخة/موعد/استحقاق12أو24مجمدة وقيد تفرد، ومرجعاً حقيقياً وحيداً من notification_events، ومتابعة شخصية acknowledged_at في user_notifications. due_at_utc يقبل NULL فقط لإلغاء موعد تاريخي لا يمكن تمثيل استحقاقه، وlast_checked_at يدعم انتظار المستلمين بعدالة. down يرفض بيانات التذكير/المتابعة قبلDDL؛ قيود المالية السابقة باقية. MariaDB والرجوع/الإعادة معلّقة، لاDDLحي. [العقد](../00-context/S07_GROUND_REMINDERS.md).

2026-10-28 migration58 مقبولةعلى26a38a6: MariaDB40651154688/job122691268251 SUCCESS، الرجوع58→57وإعادته55/1873، والرجوعالكاملوالإعادةإلى58معكلالقديم. قيود مراجعالنقلوالمالكXORوFKواللقطات متحققة؛ قيدا أسماءالملفات يحتفظان بشرطLFبمقارنةبايتيةصريحة لتجنبإعادةتفسيرcollationفيMariaDB. لاDDLحي. [الدليل](../00-context/S07_GROUND_FLOW.md). حالةالترشيحالتاليةتاريخية.

2026-10-28 S-07-U1/F1 مرشح: migration58 توسع reservation_attachments بمرجع ground_transport_order_id حقيقي مع XOR مالك واحد تذكرة/نقل، وتضيف مرجع النقل الثالث للمالية وقيود نفس السجل السابقة/المستبدلة. ملفات النقل0..10؛ التذاكر لا تتغير. down يرفض وجود بيانات نقل قبل أيDDL، وإلا يعيد شكل57. القبول علىMariaDB قيد الفحص، لاDDLحي. [العقد والدليل](../00-context/S07_GROUND_FLOW.md).

2026-10-28 S-07-C1 مقبولe6246c4: مخطط النقل55–57 وقيوده وتسلسلGRD والحفظالذري مرّت علىMariaDB40583230838،136/1289ثلاثمرات، مع الرجوع والإعادة وكل القديم. أصل ووجهةTEXTبحد65535بايت دون حد190حرفاً مخترعاً؛ الأسماء190. لا توسيع مراجع المرفقات/المالية أو تذكيرعامل في هذه البطاقة ولاDDLحي. [القبول والحدود](../00-context/S07_GROUND_CREATION.md). وصف الترشيح التالي تاريخي.

2026-10-27 S-07-C1 مرشح قيد المراجعة: migrations55–57 تضيف `ground_transport_orders` بعلاقات حقيقية للمستخدم والقسم والمورد وأمر الإنشاء، و`ground_sequences` وتهيئته المحمية. النقل مستقل عن `air_tickets`؛ لا أعمدة ربح محفوظ أو arrival_confirmed أو sent_to_finance. لا تغيير مراجع المرفقات أو المالية في هذه الحزمة، ولا HTTP أو DDL حي. قبول MariaDB والرجوع والإعادة مطلوب قبل اعتماد التنفيذ. [العقد والحدود](../00-context/S07_GROUND_CREATION.md).

2026-10-27 S-06-U1 لا تضيف ترحيلاً أو جدولاً: يبقى العدد54. لقطات ملفات التصحيح تضيف `scan_status` إلى `id/name` بلا مسار أو hash؛ إثبات الإرسال التاريخي يشترط لقطة إزالة حقيقية شهدت الملف available قبل الإزالة وغيابه بعدها مع نفس التذكرة/الفاعل/الوقت. الإزالة منطقية وتحتفظ بالبايتات والبيانات؛ القديم بلا الإثبات يبقى محجوزاً. `4ddbe65` مقبول على MariaDB40479098819 قبل وبعد الإعادة؛ لاDDLحي. [العقد](../00-context/S06_TICKET_CORRECTION_UI.md).

2026-10-27 migration54 `reservation_revisions` مقبولة على `ebca621`: مرجع ticket/command/actor حقيقيRESTRICT، الأمر فريد ونسخ الانتقال فريدة لكل تذكرة، لقطاتJSONقبل/بعد وحقول متغيرة وسبب ووقت، ورفض down عند وجود سجلات. لا عمود للنقل قبل إنشاء جدوله الفعلي. MariaDB40474068114 أثبتت القيود والرجوع المعزول والإعادة الكاملة؛ لاDDLحي. [العقد والدليل](../00-context/S06_TICKET_CORRECTION.md).

2026-10-26 migration53 مقبولة على `f0fc0db`: typed `air_ticket_id` فيfinance_notifications و`reservation_attachment_id` فيfinance_notification_attachments، XOR مع مراجع الفيزا وFK حقيقيةRESTRICT وروابط نفس التذكرة. `preparation_checked_at` لترتيب فحص الجاهزية، وsource_module=reservations لإنذار المالية. nullableمراجعالفيزا لا يلغي وجوب مالك واحد. MariaDB40310001925 أثبتت القيود والرجوع إلى شكلVisa السابق ثم الإعادة؛ لاDDLحي. [العقد](../00-context/S05_TICKET_FINANCE.md).

2026-10-26 قبول migration52 على `8c35df0`: MariaDB40301674304/job121500808539 ناجحة، مجموعة32/477 قبل وبعد الإعادة وschema52 المعزول2/47؛ down يرفض الجدول المستخدم، والرجوع الفارغ وإعادة الإنشاء ناجحان. كل قيود52 مقبولة في قاعدة الاختبار فقط؛ لاDDLحي. [الدليل](../00-context/S04_TICKET_FORM.md). حالة الترشيح أدناه تاريخية.

2026-10-26 S-04-U2 مرشح8c35df0: migration52 `reservation_attachments` بمفتاح تذكرة حقيقي وFK رافع/مزيل RESTRICT، storage_key عشوائي فريد، حدودMIME/الحجم/hash، وتماسك scan/removal timestamps. runtime يكتبpending_scan فقط؛ الملفات علىdiskخاص لاwebroot ولاserve. downيرفضالجدولالمستخدم. قبولMariaDBالكامل قيدالفحص، لاDDLحي. [العقد والدليل](../00-context/S04_TICKET_FORM.md).

2026-10-26 S-04-C1 مقبولة59ccc0c: migrations49/50 تسلسلTKT عالمي وتهيئته،51 عمود creation_command_id اختياري تاريخياً وفريد وFK حقيقي RESTRICT إلىcommand_attempts؛ خدمة الإنشاء تكتبه دائماً. down يرفض الحالة المستخدمة. MariaDB40243225170 اجتازت34/725ثلاث مرات ومخطط87/726ثلاث مرات والرجوع والإعادة وكل السابق؛ لا ترحيل حي. [العقد والأدلة وحدود الربط](../00-context/S04_TICKET_CREATION.md).

2026-10-26 S-04-DB1 مقبولة8dffa33: migrations000046–48 للموردين والتذاكر وأسطر الأجور، تتضمن العادي والريفوند وقيوداً فعلية؛ حدود النصوص موثقة من D:/RES/database/schema.sql. MariaDB CI40240686536 ناجحة؛87حالة/725تأكيداً ثلاث مرات مع الرجوع وإعادة الإنشاء وكل البوابات القديمة. لا ترحيل حي أو خدمة حفظ. [العقد والأدلة والحدود](../00-context/S04_RESERVATION_SCHEMA.md).

2026-10-24 V-BASIC2 مصدر `546f628` متحقق على MariaDB `40047136676`، لم يُرحّل حياً: ترحيل44 يتيح سياق ملف مقترح مع الحفاظ على قواعد الأسماء، وترحيل45 يضيف تصريح اختبار ملف محدد مرتبطاً بالطلب والملف والمخوّل وبصمة المحتوى.10حالات/467تحققاً أولاً وبعد إعادة الإنشاء و3/84للجداول منفصلاً. وصف القيود والرجوع وحدود Staging في [بطاقة ملفات الدورة](../00-context/S03_VISA_BASIC_FILES.md). تصريح الاختبار ليس نتيجة فحص؛ آخر قراءة حية تثبت28ترحيلاً فقط.

2026-10-23 V-FIN2e-a verified eb392c6: shared notification_events/user_notifications migrations42/43 accepted on actualMariaDB42cases283assertions initial/twoisolated/full plus GeneralCI/alloldgates. Storageidentity/RESTRICT/history/read-resolution separation only; recipient authorization/selection, matching successful all-delivered resolution and runtime/Push/UI remain service work. [Exact evidence/next slice](../00-context/S03_FINANCE_ALERTS.md). No live migrations.

2026-10-23 V-FIN2e-a local candidate: migrations42/43 add the designed shared notification_events/user_notifications persistence only. One finance-failure event per financial notification, one inbox row per event/user, independent read/shared resolution, RESTRICT history and populated-down refusal. No active-head/creator selection, Owner exclusion, resolution proof, producer/worker/UI/Push implementation is implied. Actual MariaDB acceptance pending; [contract and evidence](../00-context/S03_FINANCE_ALERTS.md). Existing schemas/runtime unchanged.

2026-10-23 V-FIN2d-a accepted a1994c1: migration41 `finance_manual_retries`,25realMariaDB158assertions initial/isolated/full in run39921097452; alloldgates retained. Durableintent storage only, matching/authority/immutableconsumption remains service responsibility. No live migration. [Evidence](../00-context/S03_FINANCE_RETRY.md).

2026-10-23 V-FIN2d-a local candidate adds only migration41 `finance_manual_retries`, durable per-recipient manual retry intent with pending uniqueness and consuming-attempt link. Identity/manual-actor consistency and authorization are service obligations, not schema guarantees. Actual MariaDB verification required; no live migration or manual sender yet. [Contract and evidence](../00-context/S03_FINANCE_RETRY.md).

2026-10-22 V-CHG2 migration39 employee_note and operational change/atomic queued finance producer accepted on54cb7bd, actualMariaDB39763457272 with46newcases1476assertions threepasses; existing review schema142/883 and snapshot schema116/704 preserved. No live migration, newattachment contexts or worker tables. Canonical docs/00-context/S03_VISA_CHANGE_COMMANDS.md.

2026-10-22 V-CHG2 مرشح محلي: migration39 تضيف employee_note اختيارية مؤرخة مع كل مقترح، مع رفض حذفها عند وجود سجل مقترحات. خدمات طلب التعديل والإشعار المالي الذري تستخدم الجداول المعتمدة36–38 دون مخطط مالي موازٍ. تحديث اختبار شكل المراجعة فقط بإضافة العمود والقيد المتوقعين؛ التحقق الفعلي على MariaDB مطلوب. [العقد والحدود](../00-context/S03_VISA_CHANGE_COMMANDS.md). لا ترحيل حي أو SMTP أو واجهة جديدة في هذه الشريحة.

2026-10-22 V-FIN1b مقبولة على3fe9910: جداول اللقطات المالية الثلاثة36–38 اجتازت MariaDB39757549381 الفعلية،116اختباراً/704تحققاً ثلاث مرات، مع بقاء كل بوابات التراجع السابقة ناجحة. [العقد والأدلة والحدود](../00-context/S03_VISA_CHANGE_LIFECYCLE.md). لا ترحيل حي ولا منتج أحداث أو إرسال مالي بعد؛ فقرات المرشح أدناه تاريخية.

2026-10-22 V-FIN1b مرشح محلي: migrations36–38 تضيف finance_notifications وfinance_recipients وfinance_notification_attachments بلقطات النسخة/المستلمين/الملفات، دون خدمة إنتاج أو بريد. مفاتيح فعلية للفيزا ونسختها وروابط الإشعار السابق والبديل ضمن الطلب نفسه؛ دعم الوحدات الأخرى يأتي بمراجع فعلية عند تنفيذها، لا أعمدة وهمية. مراجعة المصدر مكتملة والتحقق الفعلي على MariaDB مطلوب؛ [العقد والحدود](../00-context/S03_VISA_CHANGE_LIFECYCLE.md). لا ترحيل حي أو ادعاء إرسال؛ فقرات عدم وجود هذه الجداول أدناه تاريخية.

2026-10-21 V-FIN1a مقبولة علىec51194/runtime9226a5c: migration000035 وجدول `finance_routes` متحققان فعلياً على MariaDB39570525463،14اختباراً/332تحققاً ثلاث مرات مع التراجع المنفصل والكامل. [العقد والأدلة](../00-context/S03_FINANCE_RECIPIENTS.md). لا ترحيل حي ولا جداول إرسال مالي منفذة بعد؛ فقرات الترشيح السابقة أدناه تاريخية.

2026-10-21 V-FIN1a مرشح قيد التنفيذ، وليس قبولاً أو ترحيلاً حياً: جدول `finance_routes` الوحيد في migration000035 يحفظ مستلمي كل نوع حدث مالي لكل قسم بفترات سريان مؤرخة ومفاتيح خارجية فعلية وحارس عنوان مفتوح فريد. صفر مدة مسموح للفترة عند تساوي دقة التوقيت؛ لا تعديل للعناوين أو بدايات الفترات التاريخية. [نطاق المخطط والاختبارات](../00-context/S03_FINANCE_RECIPIENTS.md). لا جداول إشعارات أو لقطات إرسال أو محاولات بريد بعد، ولا أثر على قواعد الأنظمة القديمة. التحقق الفعلي على MariaDB والمراجعة المستقلة مطلوبان قبل القبول.

2026-10-21 تصحيح الحالة التاريخية: V-REV1 persistence مقبولة على3baccd1 وفق [بطاقة المراجعة](../00-context/S03_VISA_REVIEW.md)، وليست مرشحاً حالياً. واجهات V-REV3 مقبولة على2373382 دون أي تغيير مخطط إضافي؛ فقرات الترشيح السابقة أدناه تاريخية.

2026-10-20 V-REV1 مرشح قيد التنفيذ: migrations000030–34 لحفظ جولات التصحيح وطلبات التعديل ونسخ المقترحات وحقول المراجعة وحارس مراجعة واحد لكل طلب. قرارات المقترحات محفوظة مستقلة، مع FK مركب للطلب/النسخة وحارس XOR محدد النوع. [العقد والتحقق](../00-context/S03_VISA_REVIEW.md). لا تعديل لبيانات الطلب الحالية أو ترحيل حي؛ MariaDB والمراجعة مطلوبتان قبل القبول، والخدمات والواجهات لاحقة.

2026-10-18 V2-b مقبولة على f5487349: migrations000023–28 وثلاثة جداول جديدة وعمودان مطلوبان وفق النموذج المعتمد، مع101اختبار خلفية/976تحققاً ثلاث مرات على MariaDB واختبارات مخطط الطلب136/758 ثلاث مرات وجميع بوابات التراجع السابقة. [أدلة القبول](../00-context/S03_VISA_CREATE_BACKEND.md). لا ترحيل حي، استقبال المرفقات pending_scan فقط، وواجهة الإنشاء والماسح والمالية ليست منفذة بهذه الدفعة؛ فقرات الترشيح أدناه تاريخية.

2026-10-18 V2-b مرشح تنفيذ للنموذج المعتمد: command_attempts وvisa_request_sequences وvisa_attachments، وpreparation_status للطلب وcommand_id للانتقال، في migrations000023–28. حفظ ذري مع نسخة أولى وتدقيق، عداد مستقل لا يعاد استخدامه، مرفقات private/pending_scan فقط وفق D-249. العقد والاختبارات في [بطاقة الخلفية](../00-context/S03_VISA_CREATE_BACKEND.md). لا إعادة تصميم للأعمال، ولا migrations حية؛ MariaDB CI الفعلية مطلوبة قبل القبول.

2026-10-18 قبول V2-a: جداول `visa_requests`, `visa_travelers`, `visa_request_versions`, `visa_state_transitions` في migrations000019–22 متحققة على المصدر152acf5، CI39070127199 وMariaDB39070127154 ناجحان؛131اختباراً/723تحققاً ثلاث مرات مع كل بوابات التراجع السابقة. [مرجع العقد والأدلة](../00-context/S03_VISA_REQUEST_CREATE.md). لا ترحيل حي أو إنشاء طلب تشغيلي؛ اعتماديات المحاولة والعداد والتجهيز والمرفقات لا تزال لاحقة قبل إتاحة مستهلكها. السطر المرشح أدناه تاريخي.

2026-10-18 V2-a مرشح مخطط الطلب: migrations000019–22 تضيف `visa_requests`, `visa_travelers`, `visa_request_versions`, `visa_state_transitions` وفق النموذج المعتمد، بلا إعادة تصميم. قيود الحقول والعلاقات والعملة والمبالغ الدقيقة ولقطات الدليل والمسار والنسخ موثقة في [بطاقة الإنشاء](../00-context/S03_VISA_REQUEST_CREATE.md). تحقق131حالة MariaDB الفعلية ما يزال مطلوباً؛ لا إنشاء طلب تشغيلي أو بيانات حية أو نشر. هوية المحاولة والعداد والتجهيز والمرفقات والمراجعات والمالية تبقى اعتماديات لاحقة قبل إتاحة مستهلكها.

2026-10-17 قبول V1-a النهائي: جداول دليل الفيزا الأربعة في المصدر `eae2cd4` متحققة فعلياً على MariaDB المعزولة (53 اختباراً / 265 تحققاً، ثلاث مرات مع التراجع المعزول والكامل)، مع بقاء فحوص الهوية والاستعادة. [مرجع الأدلة والخطوة التالية](../00-context/S03_VISA_DELIVERY.md). لا migrations حية ولا دليل أو طلبات تشغيلية بعد؛ سطر «مرشح» التالي يوثق المرحلة السابقة فقط.

2026-10-17: أول مرشح تنفيذ للفيزا V1-a يضيف فقط `visa_countries`, `visa_suppliers`, `visa_types`, `visa_services` في migrations000015–000018 وفق [المخطط المعتمد](data-model/03-visa-requests.md) و[بطاقة الدفعات](../00-context/S03_VISA_DELIVERY.md). لا تغيير لتصميم الأعمال ولا جداول طلبات/مالية جديدة هنا؛ علم `requires_transport_route` صريح للخدمة، والأسماء الإنجليزية اختيارية وفق D-149. التنفيذ قيد التحقق المستقل وMariaDB CI؛ لا migrations حية ولا بيانات دليل فعلية أو واجهات تشغيل. يرفض التراجع جداول معبأة.

2026-10-16: مرشح P1 يضيف جدول `password_reset_tokens` وفق [قاموس الهوية](data-model/01-identity-organization-access.md)؛ ينفذ Claude ويراجع Codex وفق [بطاقة الاستعادة](../00-context/S02_PASSWORD_RECOVERY.md). طلب استعادة الفريق فقط، دون إرسال/استهلاك/HTTP أو تغيير قواعد الأدوار. اختبارات MariaDB قيد التحقق، ولا migrations حية أو نشر للاستعادة.

تحديث سياسة الدخول فقط 2026-10-15: [D-244/D-245](../00-context/DECISIONS.md) يعتمدان مدخلاً موحداً وإلغاء اشتراط TOTP عن المالك. لا يتغير مخطط الأعمال المعتمد ولا تحذف الجداول أو السجلات التاريخية بهذا القرار. أوصاف إلزام TOTP الأقدم تُقرأ مع هذا التحديث؛ التنفيذ والفحوص في [S-02-VUEXY-AUTH](../00-context/S02_VUEXY_AUTH.md).

AUTH8b-0 مقبولة ككود ومراجعة Claude وMariaDB حقيقية على ba6bdf2 في PR #25، وفحوص الرأس النهائي قبل الدمج: مخطط التدقيق وتاريخ حالة المستخدم في migration000012/000013، وفق [قاموس الهوية](data-model/01-identity-organization-access.md) و[مرجع البطاقة](../00-context/CLAUDE_S02_AUTH8B0_REVIEW.md). لا خدمة تفعيل/جلسات مخولة أو ترحيل بيانات حية. نطاق قسم السجل مستقل عن لقطة قسم المنفذ، ودوره وقت الفعل محفوظ، والتراجع عن جدول غير فارغ مرفوض.

- S-02-AUTH4 مكتملة ككود ومراجعة وCI على MariaDB معزولة: مخطط `recovery_email_changes` للتحقق الأول و`outbox_events` لحفظ نية الإرسال؛ رمز مجزأ فقط، اقتران hash/expiry، تحدٍ نشط واحد للحساب، وFK إلى users. لا worker أو SMTP أو حساب active. مرجع التنفيذ: `../00-context/CLAUDE_S02_AUTH4_REVIEW.md`؛ بقية جداول الخدمات المشتركة ما زالت تصميماً.

- S-02-ID4: `owner_bootstrap` حارس singleton أول Owner، FK إلى users ووقت UTC؛ إتمامه ذري مع إنشاء المستخدم والدور، وrollback بعد الإتمام مرفوض. لا يمثل audit_events العام ولا يعطي جلسة؛ مكتمل ككود ومراجعة وCI على MariaDB معزولة، وأمر التهيئة مقفل حتى جاهزية المصادقة بالمراجعة.

الحالة: `مغلق تصميمياً بالمراجعة الداخلية T-007؛ جداول departments وroles وusers وaccount_code_sequences وowner_bootstrap مكتملة ككود ومراجعة وCI فقط؛ بقية الجداول لاحقة، ولا حسابات أو قاعدة Staging فعلية`

## حزم المخطط التنفيذي

- [الشجرة الجامعة الاعتيادية](data-model/00-unified-data-model.md): فهرس واحد للوحدات الخمس وروابطها العابرة مع حدود المسودة.
- [الشجرة الجامعة التفاعلية](data-model/00-unified-data-model.html): مخطط صناديق وأسهم للنظام ثم لكل وحدة، مع انتقال بالنقر إلى الجداول والعلاقات العابرة بين الوحدات، وفهرس بحث وعرض اعتيادي وروابط المصادر الخمسة؛ تعمل محلياً دون خدمة خارجية.
- [الهوية والتنظيم والوصول](data-model/01-identity-organization-access.md): مسودة الدفعة الأولى للجداول والعلاقات والقيود والمعاملات واختبارات القبول. تنفذ S-02-ID0 جدولي الأقسام والأدوار؛ S-02-ID1 تضيف users؛ S-02-ID2 تضيف جدول عدادات الرموز محلياً قيد التحقق، ولا تمثل بقية المسودة migrations منفذة.
- [شجرة الهوية والتنظيم المرئية](data-model/01-identity-organization-access.html): نسخة HTML مستقلة لعرض العلاقات في المتصفح عندما لا يعرض المحرر مخططات Mermaid.
- [الحجوزات والنقل البري](data-model/02-reservations-ground-transport.md): مسودة T-007 للجداول والعلاقات والقيود والفهارس والمعاملات واختبارات القبول، دون migrations.
- [شجرة الحجوزات والنقل البري المرئية](data-model/02-reservations-ground-transport.html): ملف HTML مستقل لعرض فرعي التذاكر والنقل ومسار المالية.
- [طلبات الفيزا](data-model/03-visa-requests.md): مسودة T-007 لجذر الطلب والدليل والمسافرين والمراجعات والنسخ والمرفقات والمالية والقيود والاختبارات.
- [شجرة طلبات الفيزا المرئية](data-model/03-visa-requests.html): ملف HTML مستقل لعرض محاور حالة الطلب والمراجعة وتسليم المالية وعلاقاتها.
- [الدوام](data-model/04-attendance.md): مسودة T-007 للحركات والجلسات وتصحيح HR واستثناءات التقويم والتذكيرات والتقارير واختبارات القبول.
- [شجرة الدوام المرئية](data-model/04-attendance.html): ملف HTML مستقل لعرض علاقات الحركة والجلسة والتسوية والتقويم والتذكير.
- [الجداول المشتركة](data-model/05-shared-services.md): مسودة T-007 للأوامر وOutbox وبريد المالية ولقطة مرفقاته المشتركة وفق D-194 والتنبيه الداخلي والتدقيق والإعدادات، مع القيود والاختبارات والأسئلة المفتوحة.
- [تدفقات العمل المتبقية](data-model/07-workplace-flows.md): تصور I-05 للمحادثة والتكليفات والتعاميم والملفات الإدارية والتصدير، مع روابطها بالهوية والإشعارات والتدقيق. أسماء الكيانات مرشحة وليست قاموس جداول نهائياً.
- [المحادثة الداخلية](data-model/08-internal-chat.md): مسودة T-007 لقاموس جداول الحوار وصلاحيات الأرشيف التاريخية والتزامن والإشعارات والفهارس واختبارات القبول، دون migrations أو اعتماد نهائي.
- [التكليفات والتعاميم](data-model/09-assignments-announcements.md): مسودة T-007 لجذر التكليف والتعميم ولقطات المستلمين والإنجاز والاطلاع والمرفقات ومنع التكرار، مع أسئلة وظيفية مفتوحة قبل الاعتماد.
- [الملفات الإدارية وONLYOFFICE](data-model/10-admin-files.md): مسودة T-007 لمنح الوصول والملفات والإصدارات وجلسات التحرير والحفظ الآمن والاستعادة، مع فصل CRM كمصدر حقيقة عن محرر المستند الخارجي.
- [التقارير والتصدير](data-model/11-reporting-exports.md): مسودة T-007 للعروض المحفوظة وطلبات التصدير والملفات الخاصة والجدولة ومحاولات التسليم، مع منع التكرار وإعادة فحص الصلاحية.
- [شجرة الجداول المشتركة المرئية](data-model/05-shared-services.html): ملف HTML مستقل يوضح فصل البريد المالي عن إشعار المستخدم وتسلسل معالجة الفشل.
- [مراجعة التكامل الداخلية](data-model/06-integration-review.md): ملكية الجداول العابرة، التناقضات المصححة، ومصفوفة توزيع إثباتات I-01 إلى I-06 على بطاقات التنفيذ.

## النواة المعتمدة — الدفعة الأولى

### الحساب والقسم الحالي

- `users`: هوية موحدة لكل الحسابات البشرية وحالتها ورمز الموظف الدائم الفريد ومرجع القسم والدور الحاليين واللغة وإعدادات الحساب المباشرة، من دون كلمة مرور مقروءة أو قابلة للعكس.
- يخزن `users` اسمي عرض إلزاميين `display_name_ar` و`display_name_en`؛ تعرض كل لغة الاسم المقابل، ويفهرس الاسمان للبحث المناسب من دون دمجهما في قيمة واحدة أو استخدام أحدهما بديلاً صامتاً عن الآخر.
- يحتفظ `users` ببريد استرداد فريد عند الحاجة ووقت توثيقه، ولا يعد البريد صالحاً للاسترداد قبل نجاح التحقق منه.
- يعامل بريد الاسترداد كبيان أمني محمي بسياسات إخراج خادمية: كامل لصاحب الحساب وHR والـOwner، ومقنع لرئيس القسم بعد الإنشاء، ومحجوب عن التقارير والصادرات العامة. تحفظ إعادة التهيئة كحدث تدقيق ولا تستبدل التحقق من البريد الجديد وفق D-179.
- لا يضاف رقم هاتف إلى `users` في النسخة الأولى؛ لا توجد قاعدة عمل تستخدمه، وتبقى المصادقة والاسترداد وTOTP مستقلة عنه وفق D-171.
- حالة أعمال `users.status` مضبوطة إلى `pending_first_login`, `active`, `suspended`, `terminated`، مع سبب ووقت ومنفذ للإيقاف أو الإنهاء في تاريخ مستقل أو التدقيق.
- أدوار HR والـOwner غير خاضعة للدوام وفق D-172؛ تمنع خدمات المجال إنشاء جلسة دوام أو مطالبة أو تذكير لهما، ولا يعتمد المنع على إخفاء الواجهة وحده.
- حقول القفل الأمني ومحاولات الدخول منفصلة عن `status`، حتى لا يختلط هجوم تسجيل الدخول بقرار الموارد البشرية.
- `departments`: الأقسام الحالية والمستقبلية وبياناتها المرجعية وحالة مضبوطة إلى `active` أو `inactive`؛ لا يحذف القسم نهائياً.
- يمنع قيد خدمة ذري تعطيل القسم إذا بقي فيه مستخدم نشط أو سجل أعمال مفتوح. يسبق التعطيل نقل المستخدمين ومعالجة السجلات المفتوحة، ولا تكفي إخفاءاته في الواجهة.
- القسم المالي التشغيلي الفعّال يحتاج رئيس قسم بحساب `active` ودور `department_head` وعضوية حالية فيه؛ لا يُفعّل قسم جديد قبل تعيينه، ولا تُزال صلاحية آخر رئيس أو عضويته بإيقاف/إنهاء/نقل/تغيير دور متزامن وفق D-190. في قسم الموارد البشرية يقوم الحساب ذو دور `hr` بهذه المسؤولية من دون دور `department_head` إضافي، ويلزم حساب HR فعّال واحد على الأقل وفق D-191.
- القسم غير النشط مستبعد من خيارات الإسناد والإنشاء الجديدة، لكنه يبقى مرجعاً صالحاً للسجلات التاريخية والتقارير. تحفظ عملية التعطيل أو إعادة التفعيل والسبب والمنفذ والوقت في سجل التدقيق، ولا يملك إعادة التفعيل إلا الـOwner.
- كل موظف له قسم حالي واحد فقط، ويستخدم هذا المرجع لمساحة العمل والصلاحيات الحالية.

### تاريخ انتقال القسم

- `user_department_transfers`: سجل إضافة فقط يحفظ المستخدم والقسم السابق والجديد ووقت السريان والسبب والمنفذ وطلب النقل المرتبط عند وجوده.
- طلب النقل المعلق يحمل مقدم الطلب وحالة مضبوطة وقرارها؛ يسمح D-181 لمقدمه أو HR أو الـOwner بإلغائه ضمن نطاقهم، مع سبب إلزامي للإلغاء الإداري ومنع إعادة فتح الطلب المحسوم.
- لا ينفذ النقل بتحديث صامت لحقل القسم؛ ينشأ حدث النقل أولاً ثم يحدث القسم الحالي ضمن معاملة واحدة، وتبطل جلسات الموظف.
- لا يغير النقل `department_id` المخزن على أي طلب أو تذكرة أو حركة أو حدث سابق؛ التقارير التاريخية تستخدم قسم السجل وقت إنشائه أو وقوعه.
- يكمل الموظف سجلاته القديمة المفتوحة وفق D-035، وبعد إغلاقها تبقى له للقراءة فقط ولا تنتقل ملكيتها لموظف آخر.

### الدور النشط وتاريخه

- `roles`: قائمة أدوار نظامية مضبوطة تبدأ بـEmployee وDepartment Head وHR وOwner، وقابلة لإضافة Finance لاحقاً من مسار إداري مضبوط لا من نص حر.
- لا ينشأ جدول صلاحيات ديناميكية أو تخصيص صلاحيات لكل مستخدم في النسخة الأولى؛ تربط سياسات التطبيق الخادمية الأدوار الثابتة بالأفعال المعتمدة وفق D-180، وتؤجل أي توسعة إلى قرار ومصفوفة مستقلة.
- إعادة تهيئة TOTP إجراء أمني مستقل مع سبب ومنفذ وتأكيد بريد موثق وإبطال الجلسات، وفق D-182؛ لا يحفظ السر القديم في سجل التدقيق، ولا يُنفذ مسار طوارئ آخر Owner قبل اعتماده.
- يحتفظ `users` بـ`current_role_id` واحد فقط؛ لا توجد عضويات أدوار متراكبة في النسخة الأولى.
- إنشاء أول Owner عملية Bootstrap أحادية الاستخدام خارج مسارات إدارة المستخدمين الاعتيادية. بعد إغلاقها، يتطلب إنشاء Owner جديد Owner حالياً وإعادة مصادقة قوية وتدقيقاً، وتفرض خدمة المجال بقاء Owner نشط واحد على الأقل وفق D-176.
- قسم الموارد البشرية صف فعلي في `departments`. يمكن ربط موظفين عاديين أو حسابات بدور HR به؛ لا تُستنتج صلاحية HR من `current_department_id`، بل من الدور والسياسات الخادمية. يسمح النموذج بأكثر من حساب HR ولا يفرض فريدة على الدور أو القسم، مع تأجيل التفويض الجزئي إلى قرار لاحق وفق D-173.
- تهيأ `departments` أولياً بصفوف الفيزا والحجوزات والموارد البشرية، ولكل منها اسما عرض عربي وإنجليزي إلزاميان وحالة تفعيل وترتيب. النقل البري ليس قسماً، والمالية لا تنشأ كقسم قبل اعتماد دخولها مستقبلاً وفق D-174.
- يفرض `departments.code` مفتاحاً فريداً ثابتاً غير قابل لإعادة الاستخدام، وتبقى `name_ar` و`name_en` و`display_order` و`status` قابلة للتعديل المدقق. تعتمد القواعد والتكاملات الرمز أو المفتاح الداخلي لا نص الاسم وفق D-175.
- `user_role_changes`: سجل إضافة فقط يحفظ الدور السابق والجديد ووقت السريان والسبب والمنفذ.
- الصلاحية الفعلية تنتج من الدور النشط والقسم الحالي وسياسة الوحدة؛ الاستثناء الوظيفي للدور لا ينشئ دوراً إضافياً على الحساب.
- ينفذ تغيير الدور وتحديث المرجع الحالي وإبطال الجلسات ضمن عملية واحدة مدققة، ولا يمنح رئيس القسم Owner أو HR عبر إدارة المستخدمين الاعتيادية.
- يسمح لعدة حسابات في القسم نفسه بحمل دور Department Head في الوقت نفسه؛ لا يوجد قيد فريد على `(department_id, role_id)`، وتبقى الأفعال منسوبة إلى `actor_user_id` الفردي وفق D-125.

### قيود وفهارس لازمة لهذه الدفعة

- رمز الحساب فريد ودائم ولا يعاد استخدامه بعد إيقاف الحساب. يستخدم الموظفون ورؤساء الأقسام السابقة `CR-` نفسها، وتستخدم حسابات HR السابقة `HR-` وحسابات الـOwner السابقة `OWN-` وفق D-169؛ لا تُشتق الصلاحيات من السابقة.
- تولد رموز الحسابات خادمياً من تسلسلات آمنة منفصلة حسب السابقة، ولا تقبل إدخالاً أو تعديلاً يدوياً. تفرض القاعدة الفريدة وعدم إعادة الاستخدام وتمنع سباق توليد الرمز وفق D-177.
- لا يحذف صف `users` نهائياً؛ الإيقاف وإنهاء الخدمة حالات محفوظة، وتبطل الجلسات ورموز الاسترداد عندهما.
- عودة مستخدم منتهي الخدمة تنشئ صف `users` جديداً ورمزاً جديداً مع مرجع اختياري للحساب السابق يثبت فقط بعد تحقق إداري مدقق؛ لا إعادة فتح `terminated` ولا نقل لسجلات العمل أو صلاحيات القراءة القديمة وفق D-183. تُزال وسائل الدخول وبريد الاسترداد من الحساب المنتهي عند الإنهاء وفق D-184، ويُعاد توثيق البريد على الحساب الجديد دون كسر قيد التفرد.
- `current_department_id` مفتاح خارجي لقسم فعال عند إنشاء الحساب أو تنفيذ النقل.
- يمنع نقل صوري من القسم إلى القسم نفسه، ويلزم السبب والمنفذ ووقت السريان.
- تفهرس انتقالات الموظف حسب `(user_id, effective_at)` وحسب القسم الجديد ووقت السريان لتقارير الحركة.
- تحمل سجلات المجال `department_id` تاريخياً ولا تستنتجه التقارير من القسم الحالي للموظف.
- يفهرس تاريخ تغييرات الدور حسب `(user_id, effective_at)`، ويمنع وجود أكثر من تعيين دور ساري للحساب في الوقت نفسه.
- يفهرس `users` حسب `(current_department_id, current_role_id, status)` للوصول السريع إلى رؤساء القسم النشطين وموظفيه، من دون فرض رئيس واحد.
- لا ينشأ جدول `employees` موازٍ يكرر الاسم والرمز والقسم والدور؛ البيانات المتخصصة فقط توضع في جداول مرتبطة بـ`user_id`.
- `password_reset_tokens`: رمز عشوائي أحادي الاستخدام مخزن كبصمة، مرتبط بالمستخدم ووقت الإنشاء والانتهاء والاستخدام، وتبطل الرموز السابقة عند إصدار جديد أو نجاح التغيير.
- `recovery_codes`: رموز احتياطية أحادية الاستخدام مخزنة مجزأة، مع وقت الإنشاء والاستخدام أو الإبطال؛ لا يمكن للإدارة أو قاعدة البيانات عرض قيمتها الأصلية بعد التسليم الأول.
- يولد لكل مستخدم عشرة رموز عند إكمال أول دخول وتوثيق البريد؛ تحفظ المجموعة والإصدار ووقت الإنشاء، ويؤدي التجديد إلى إبطال كل رموز الإصدار السابق.
- تغيير بريد الاسترداد يحتفظ بالبريد الجديد كقيمة معلقة ورمز تحقق أحادي حتى نجاح التحقق؛ لا يستبدل البريد الموثق مباشرة، وتدقق العملية ويخطر البريد السابق.

### جلسات تسجيل الدخول والأجهزة

- `user_sessions`: جلسة مستقلة مرتبطة بـ`user_id` ومعرف جهاز ثابت للتطبيق، وتحفظ تسمية الجهاز وملخص User-Agent الآمن وIP ووقت الإنشاء وآخر نشاط ووقت الانتهاء المطلق ووقت الإبطال وسببه ومن نفذه عند وجوده.
- لا يخزن رمز الجلسة الخام في الجدول؛ يخزن معرف أو بصمة آمنة غير قابلة لإعادة استعمالها لتسجيل الدخول، وتظل أسرار المصادقة ضمن آلية Laravel الآمنة المعتمدة لاحقاً.
- يفهرس الجدول حسب `(user_id, revoked_at, absolute_expires_at)` لعرض الجلسات النشطة وإبطالها بسرعة، وتستبعد المنتهية أو المبطلة من العد.
- يفرض حد جهازين نشطين داخل معاملة وقفل مناسبين عند إصدار الجلسة، فلا يسمح طلبان متزامنان بتجاوز الحد. لا تعتمد الحماية على عدّ الواجهة.
- عند بلوغ الحد لا تُنشأ جلسة للجهاز الثالث ولا تُلغى الأقدم تلقائياً. بعد التحقق من الهوية يعرض الخادم جلسات الحساب المسموحة للاختيار، ويسجل إبطال الجلسة المختارة قبل السماح بمحاولة دخول جديدة مستقلة.
- تسجل الجلسة `last_activity_at` ويطبق خمول 60 دقيقة وحد مطلق 12 ساعة؛ لا يمدد النشاط الحد المطلق.
- يستطيع المستخدم رؤية جلساته وإبطال جلسة بعينها. وتبطل جميع جلساته عند تغيير كلمة المرور أو الدور أو القسم أو حالة الحساب، مع حفظ سبب الإبطال من دون كشف الرمز.

### معرفات سجلات الأعمال وعدم الاختفاء

- تستخدم الجداول مفاتيح داخلية رقمية للعلاقات والفهارس، ومعرفاً عاماً فريداً ثابتاً للعرض والبحث والتقارير.
- البادئات الأولية: `VIS` للفيزا، و`TKT` للتذكرة، و`GRD` للنقل البري، و`EXP` لطلب التصدير؛ الصيغة تتضمن السنة وتسلسلاً صفرياً ولا تعيد استخدام رقم.
- يفرض قيد `UNIQUE` على المعرف العام لكل نوع، ويولد داخل معاملة آمنة من التزامن لا عبر قراءة آخر رقم ثم زيادته بلا قفل.
- ترتبط محاولة الإنشاء بهوية المستخدم ونوع الفعل ومفتاح المحاولة وبصمة المحتوى ومرجع النتيجة؛ تكرار المحاولة الصحيحة يعيد السجل نفسه ولا ينشئ نسخة.
- لا تستخدم سجلات الأعمال حذفاً نهائياً. تحمل حالات الإلغاء والإبطال والأرشفة بيانات السبب والمنفذ والوقت، وتبقى قابلة للاسترجاع في البحث والتقرير والتدقيق ضمن الصلاحية.

### استعادة النماذج المؤقتة

- `form_recovery_snapshots`: لقطة مؤقتة مشفرة مرتبطة بـ`user_id` والجهاز ونوع النموذج وسياقه، مع إصدار للحمولة ووقت آخر حفظ وانتهاء أقصاه 12 ساعة.
- ليست سجلاً تجارياً ولا تحمل معرف VIS أو TKT أو GRD ولا تدخل البحث أو التقارير أو طوابير رؤساء الأقسام.
- قيد فريد على المستخدم والجهاز وسياق النموذج يمنع تراكم لقطات متنافسة، ويستبدل الحفظ الأحدث السابق بأمان.
- تحذف بعد الإرسال الناجح أو تسجيل الخروج أو الانتهاء. المرفق المكتمل والمفحوص فقط يمكن أن يرتبط مؤقتاً؛ لا تحفظ مسارات ملفات جهاز المستخدم.

### حركات الدوام وتصحيحاتها

- `attendance_events`: سجل إضافة فقط لكل دخول أو خروج، مرتبط بالمستخدم وقسم الحدث التاريخي ونوع الدوام `regular` أو `overtime` ونوع الحركة ووقت الخادم الأصلي و`work_date` والمصدر ومفتاح منع التكرار.
- لا يحدّث وقت الحركة الأصلية ولا يحذف صفها. يفرض قيد فريد على مفتاح المحاولة ضمن المستخدم والفعل، وتعيد المحاولة المطابقة الحركة السابقة بدلاً من إنشاء حركة ثانية.
- `attendance_adjustments`: تسوية إضافة فقط ينشئها HR لإضافة حركة منسية أو تصحيح وقت حركة موجودة أو تنفيذ قرار مراجعة معتمد. تحفظ الحركة الأصلية عند وجودها، والقيمة السابقة، والقيمة الفعالة الجديدة، والسبب، والمنفذ، والوقت، وهوية المحاولة.
- لا تكتب التسوية فوق تسوية أقدم. يشتق العرض والحساب الفعالان من الأصل وتسلسل التسويات الصحيحة، وتظهر السلسلة كاملة في تاريخ الحركة والتدقيق.
- يمنع الحفظ ذرياً إذا أنتجت الحركة أو التسوية جلسة متداخلة أو أكثر من جلسة مفتوحة للموظف، وفق D-119. لا تعتمد السلامة على فحص الواجهة وحده.
- `attendance_sessions`: سجل تشغيلي يربط حركة الدخول بحركة الخروج الفعالتين ويحمل `user_id` وقسم الحدث و`work_date` ونوعاً ثابتاً `regular` أو `overtime` وحالة مضبوطة إلى `open`, `completed`, `pending_review`, `voided`.
- يفرض قيد سلامة وجود جلسة مفتوحة واحدة كحد أقصى للموظف، وتفحص المعاملة عدم التداخل مع كل جلساته الأساسية والإضافية قبل الحفظ أو التسوية.
- لا تخزن الجلسة مدة أو ساعات مجمعة كمصدر حقيقة؛ تشتق من الأوقات الفعالة للحركات المرتبطة، وتبنى منها الإجماليات والتقارير.
- عند سقف 24 ساعة يسجل النظام إغلاقاً آلياً ويحّول الجلسة إلى `pending_review`. لا تدخل في الساعات المعتمدة حتى تسوية HR واعتماده، أو تتحول إلى `voided` بسبب إذا ألغي احتسابها.

## كيانات مرشحة وليست معتمدة

- المستخدمون.
- الأقسام.
- عضوية الموظف الحالية بالقسم وسجل انتقالاته بين الأقسام.
- طلبات نقل الموظفين وحالاتها ومقدمها ومنفذها.
- الأدوار والصلاحيات.
- طلبات الفيزا.
- تذاكر الحجوزات.
- أنواع عمليات التذاكر، وتفاصيل أجور فئات الركاب، ونسخ تصحيح التذاكر.
- سجلات النقل البري.
- مراحل العمل.
- المهام والأنشطة.
- الملاحظات والمرفقات.
- الإشعارات.
- التعاميم والتكليفات الداخلية.
- المحادثات الداخلية والرسائل وحالة القراءة والحضور التقريبي.
- الملفات الإدارية وإصداراتها وجلسات تحرير ONLYOFFICE، من دون ملف شخصي مستقل لكل موظف.
- سجل التدقيق.
- الإعدادات التشغيلية وإصداراتها وفترات سريانها.
- تفضيلات واجهة المستخدم الشخصية، ومنها ترتيب عناصر لوحة الـOwner وظهورها وفترتها الافتراضية، من دون تأثير في بيانات المصدر أو قواعد الحساب.
- طلبات تصدير التقارير وملفاتها المولدة وحالات التجهيز، مع لقطة الفلاتر والنطاق والصيغة وطالب التصدير ومراجع الإشعار والفشل الآمن. يحمل الملف وقت انتهاء بعد سبعة أيام، ويبقى سجل الطلب بعد حذف الملف وفق D-099.
- العروض المفلترة المحفوظة وجدولة التقارير اليومية والشهرية ومحاولات تشغيلها، مع المالك والنطاق والفلاتر ووجهات الإشعار والبريد والحالة وآخر نجاح أو فشل آمن وفق D-101.

### كيانات إضافية ظهرت في جولة T-001

هذه ليست اقتراحات تصميم، بل كيانات موجودة فعلاً في الأنظمة الحالية ولا يقابلها شيء في القائمة أعلاه. إدراجها هنا لا يعني اعتمادها في النسخة الأولى؛ يعني أن قرار إدخالها أو تأجيلها يجب أن يُتخذ صراحةً. الدليل في `../01-planning/LEGACY_EVIDENCE_T001.md`.

- **إصدارات تصحيح السجل المقفل**: كيان مستقل يحمل رقم إصدار ولقطة قبل ولقطة بعد وقائمة الحقول المتغيرة. ليس عموداً على السجل.
- **طلب التعديل**: كيان مستقل بحالة اعتماد خاصة به، منفصلة تماماً عن حالة السجل الذي يعدّله.
- **الإرسالية وسجل محاولاتها**: مع مفتاح هوية للحدث يمنع احتساب إعادة المحاولة كحدث ثانٍ، ومفتاح دفعة يجمع محاولات الإرسال لمستلمين متعددين.
- **فشل الإرسال المالي الحرج**: يرتبط بهوية الإرسالية والسجل والقسم وعدد المحاولات وآخر سبب آمن ووقت الفشل وحالة المعالجة. ينشئ إنذاراً واحداً لكل حدث ولكل رئيس قسم معني ولمنشئ السجل، مع منع تكرار المستلم إذا كان المنشئ رئيساً؛ لا يُنشأ إنذار شخصي للـOwner، لكن يبقى الفشل ظاهراً له في لوحته وتقاريره. يسجل إعادة الإرسال وفاعلها ونتيجتها من دون إنشاء دفعة مالية مكررة وفق D-090 وD-185.
- يختار مستلمي إنذار الفشل من رؤساء `department_id` التاريخي للسجل التجاري عند حدوث الفشل، لا من قسم المنشئ الحالي؛ ينضم المنشئ إن كان حسابه `active` حتى لو انتقل، ويستبعد من الإنذار الجديد عند `suspended` أو `terminated` من دون إسقاط تنبيه رؤساء القسم. لا يمنح النقل حق إعادة إرسال أو وصولاً إدارياً جديداً وفق D-188.
- تبقى هوية إنذار الفشل مرتبطة بالإرسالية نفسها أثناء المحاولة اليدوية؛ تعرض حالته `retrying` أثناء المعالجة الفعلية و`retry_wait` عند الجدولة، ولا تُغلق حالة الفشل إلا عند `delivered` لجميع مستلمي المالية المطلوبين. عند فشل جديد يبقى/يعود `failed_attention` للإنذار نفسه بدلاً من إنشاء إنذار مكرر، وفق D-187.
- عند التسليم المؤكد تتحول حالة الإنذار المرتبط بالإرسالية إلى `resolved` مع وقت المعالجة ومرجع المحاولة الناجحة، ويبقى صف إشعار كل مستلم في تاريخه؛ `read_at` خاص بقراءة المستلم ولا يحدد انتهاء الفشل وفق D-189.
- **محاولة أمر المستخدم**: هوية ثابتة لنية حفظ أو تعديل واحدة، مرتبطة بالمستخدم ونوع الفعل وبصمة المحتوى وحالة المعالجة ومرجع النتيجة؛ تمنع إعادة طلب الشبكة من إنشاء أثر تجاري ثانٍ.
- **الإشعار الداخلي**: سجل دائم نسبياً لكل مستلم، مرتبط بحدث المصدر والوحدة، مع عنوان آمن وحالة قراءة ووقت القراءة ورابط داخلي وأولوية؛ يقيده مفتاح فريد للحدث والمستلم لمنع التكرار.
- **اشتراك Push للجهاز**: اشتراك مرتبط بالمستخدم والجهاز المسموح، مع endpoint ومفاتيح القناة وحالته وآخر نجاح أو فشل؛ لا يُعامل كبديل عن الإشعار الداخلي.
- **التكليف الداخلي**: كيان منفصل عن طلب الفيزا أو تذكرة الحجز، بدورة أولى بسيطة: إنشاء وإشعار وتم الإنجاز وفق D-057.
- **جهات الاستلام**: قائمة عناوين مصنّفة حسب نوع الحدث، لا حقل بريد واحد في الإعدادات.
- **القيم المالية والعملات**: كل مبلغ يقترن بعملته الأصلية، وتُجمع التقارير حسب العملة فقط. العملات المعتمدة في الفيزا والحجوزات والنقل هي `USD` و`AED` و`JOD` و`SYP` و`IQD` وفق D-076. لا يوجد كيان سعر صرف أو عملة أساس في النسخة الأولى وفق D-034 وADR-0006.
- **حركات الدوام**: سجل إضافة فقط بقيم دخول وخروج ورقم وردية؛ الجلسات والساعات تُشتق منه ولا تُخزن كأرقام مجمّعة قابلة للتضارب.
- **نقاط المتابعة وحالتها**: خارج نموذج CRM؛ ألغيت الميزة وفق D-056 لأنها لم تعد مستخدمة.
- **جداول المناوبات والتأخير**: خارج نموذج النسخة الأولى وفق D-078؛ يخزن الدوام حركاته ومدده الفعلية، وتؤجل جداول العمل المخططة والتأخير والخروج المبكر إلى توسعة مستقلة.
- **جلسات الدوام**: يشتق كل زوج دخول وخروج جلسة فعلية، ويسمح بعدة جلسات غير متداخلة في يوم الدوام وفق D-079. يجب أن تمنع القيود وجود أكثر من جلسة مفتوحة للموظف، وأن تمنع هوية المحاولة تكرار الحركة.
- **مراجعة الإغلاق الآلي**: الجلسة التي تبلغ سقف 24 ساعة تحفظ كجلسة مغلقة آلياً غير معتمدة، مع قرار HR اللاحق: وقت خروج فعلي مصحح واعتماد، أو إلغاء احتساب بسبب. تحفظ القيم الأصلية والجديدة والسبب والمنفذ والوقت ولا تُشتق منها ساعات معتمدة قبل القرار وفق D-083.
- **حدث التدقيق**: سجل غير قابل للتعديل من الواجهة يرتبط بالمنفذ والدور والقسم والكيان ومعرفه ونوع الفعل ونتيجته ووقته وسببه والقيم قبل وبعد وبيانات الجلسة والحدث المرتبط والمرجع الآمن للخطأ عند الحاجة. يعزل الاستعلام والتصدير حسب نطاق الدور وفق D-086، ويبقى تاريخ السجل المبسط عرضاً مشتقاً ومقيداً لا بديلاً عن حدث التدقيق.
- **الإعدادات المؤرخة**: ترتبط بنطاق الشركة أو القسم أو اختصاص HR وبمالك تعديل واضح، وتحفظ القيمة ووقت بدء السريان وتاريخ التغييرات. تقرأ العملية القيمة السارية عند إنشائها ولا تعيد الإعدادات اللاحقة تفسير الماضي وفق D-043 وD-087.
- **تعيين الدور والقسم**: لا يتغير عبر تحديث عام لملف المستخدم، بل عبر حدث إداري صريح يحفظ السابق والجديد والمنفذ والوقت ويقيد الأدوار القابلة للمنح حسب دور المنفذ. تبطل الجلسات عند التغيير، ولا يمنح دور Owner من المسار الاعتيادي وفق D-088.
- **الملف الإداري وإصداراته**: يحفظ المنشئ والجهة المخولة والنسخة الحالية وإصدارات التعديل، ويطبق نطاق رؤية قائم على الدور والمنشئ: HR والـOwner لكل الملفات، ورئيس القسم المخول لما أنشأه فقط. لا يؤدي التخويل اللاحق إلى كشف الملفات السابقة أو ملفات الآخرين وفق D-089.
- **تصحيح حركة الدوام**: لا يكتب فوق الحركة الأصلية؛ يحفظ تصحيحاً مرتبطاً بها أو حركة إدارية مضافة، مع السابق والجديد وHR المنفذ والسبب والوقت، ثم يشتق العرض والحساب الفعالين وفق D-080.
- **استثناء تقويم الدوام**: الأصل أن يمثل عطلة رسمية، مع السماح لـHR باستثناء طارئ مسبب عند الحاجة. يحفظ تاريخ البداية والنهاية والنوع والنطاق والحالة والمنشئ ووقت الإنشاء والإلغاء، ويكون نطاقه الشركة أو أقساماً أو موظفين محددين عبر جداول ربط مستقلة. لا يحذف تاريخياً؛ إلغاؤه فعل مدقق. يمنع الاستثناء الفعال تنبيه عدم التسجيل للمشمولين، ولا يحذف ساعات فعلية ولا يغيرها إلى إضافي تلقائياً وفق D-081 وD-137.
- **إعداد تذكير عدم تسجيل الدوام**: سجل مؤرخ لكل موظف يحفظ وقت التذكير وحالة التفعيل وتاريخ بدء السريان والسبب والمنفذ، مع افتراضي 12:00 ظهراً بتوقيت دمشق. لا تستبدل التغييرات التاريخ السابق، ويمكن لـHR تعطيله مؤقتاً ثم إعادة تفعيله. تقرأ عملية التنبيه الإعداد الساري لليوم، من دون تحويله إلى جدول وردية أو قيد حضور وفق D-121 وD-138.
- **تنبيه عدم تسجيل الدوام**: يرتبط بالموظف ويوم الدوام ونوع التنبيه بهوية فريدة تمنع إرساله مرتين، ويحفظ حالة ومحاولات التسليم مع مرجع إعداد التذكير الساري وفق D-082 وD-138.
- **طلبات الإجازة**: بحالة وملاحظة من HR ووقت مراجعة.
- **جلسات الأجهزة واشتراكات Push**: جلسات المتصفح مطلوبة وفق D-038، واشتراك Push مستقل لكل جهاز مسموح وفق D-041.
- **التعاميم**: مستند موجّه للشركة أو قسم مع منشئ ونطاق ووقت نشر وحالة قراءة لكل مستلم وفق D-057.
- **ملفات الموظف وإصداراتها**: تدخل النسخة الأولى بعد الوحدات الأساسية؛ CRM مصدر الحقيقة للملف والإصدار والصلاحية، وONLYOFFICE أداة تحرير خارجية وفق D-058.
- **المحادثة الداخلية والرسالة**: تدخل وفق D-067 وD-068 وD-196 إلى D-202. ترتبط المحادثة بالموظف والقسم وفترة عضويته، لا برئيس ثابت؛ يقرأ ويرد جميع الرؤساء الحاليين المخولين في حوار نشط واحد. نقل الموظف يغلق حواره النشط، ونقل الرئيس أو سحب دوره يسحب وصوله ولا يقفل حوار الموظف. الرسائل إضافة فقط، مرتبة برقم يصدره الخادم، وتمنع إعادة المحاولة تكرارها عبر `command_attempts`.
- **مؤشر القراءة ومنحة النقل**: `chat_read_cursors` مؤشر لكل مستخدم يقرأ فعلاً ولا يمنح صلاحية. `chat_transfer_read_grants` تحفظ رؤساء القسم القديم المخولين عند نقل الموظف ومهلة قراءتهم الافتراضية 90 يوماً؛ لا يرث رئيس عُيّن بعد مغادرة الموظف تلك المحادثات. يستطيع رؤساء القسم الحاليون قراءة أرشيف موظفيه ضمن فترة عضويته الجارية ولو عُيّنوا بعد بدء الحوار. يقرأ الموظف أرشيفه الخاص ولو نُقل، والـOwner بسبب وتدقيق، ولا يقرأ HR المحتوى. المرجع التفصيلي [مخطط المحادثة](data-model/08-internal-chat.md).
- **حالة الاتصال وآخر ظهور**: بيانات تشغيلية تقريبية مشتقة من نشاط بشري حديث وتبويب ظاهر، لا من الاستطلاع الآلي، ولا تعد دليل دوام. تتعامل مع الجهازين والجلسات المنتهية أو المبطلة.
- **أرشفة المحادثة**: أرشفة تلقائية بعد أربعة أشهر من آخر رسالة، وأرشفة يدوية للـOwner فقط بسبب مدقق؛ لا حذف نهائي للرسائل أو المحادثات.
- **مرفق المحادثة**: ثلاث ملفات للرسالة و5MB للملف، يمر كل منها بحالات تجهيز وتحقق وفحص وحجر قبل الإتاحة، ولا يُخزن المحتوى الثنائي في قاعدة البيانات.

## قرارات مطلوبة قبل تصميم الجداول

أُغلق نموذج بيانات الفيزا تخطيطياً بالقرارات D-139 إلى D-150. بقي تحويله إلى مخطط تنفيذي وفحوص قيود وخطط استعلام واختبارات ضمن حزمة قاعدة البيانات الكاملة. وفق D-219 تكفي المراجعة الداخلية واعتماد المالك لبدء التنفيذ بعد بقية البوابة، وتأتي مراجعة Claude لكل بطاقة عند توفره قبل قبولها للإنتاج.

- **طلب الفيزا ومسافروه**: سجل رئيسي للطلب وقائمة من 1 إلى 20 سجلاً تابعاً؛ يحمل كل سجل مسافر رقم جواز فقط في النسخة الأولى. يمنع تكرار رقم الجواز داخل الطلب، وتبقى بيانات العميل والمال على الطلب الرئيسي. التغيير اللاحق في القائمة يمر عبر نسخة مقترحة ولا يستبدل المعتمد مباشرة وفق D-139.
- **سلامة قيم الحقول**: تستخدم كل وحدة أنواعاً وقيوداً ملائمة لمعنى الحقل، مع تحقق خادمي إلزامي ورسائل واجهة واضحة. المال عدد عشري دقيق مرتبط بعملة، والتواريخ صالحة، والاختيارات محصورة بالقيم المعتمدة، والنصوص خالية من المحارف التحكمية والمحتوى غير الصالح. يوحد رقم الجواز إلى صيغة مقارنة ثابتة ويمنع تكراره داخل الطلب فقط؛ يسمح بتكراره بين طلبات مختلفة مع تنبيه غير مانع للمخول. لا تنشأ قيود فريدة عامة لمجرد تشابه القيم وفق D-140.
- **حالة طلب الفيزا وانتقالاتها**: تحفظ الحالة الحالية على الطلب كقيمة تشغيلية مفهرسة، ويحفظ كل انتقال في سجل إضافة فقط يتضمن السابق والجديد ونوع الحدث والمنفذ ودوره والوقت والسبب والمرجع. يحدث الاثنان في معاملة واحدة وتتحقق آلة حالات صريحة من الانتقال ومنع تكراره. تبقى حالة مراجعة التصحيح مستقلة عن نتيجة الفيزا، ولا تستنتج الحالة من البريد أو المرفقات وفق D-141.
- **مصفوفة انتقال الفيزا**: الإنشاء إلى `submitted` فقط؛ ثم يسمح الانتقال إلى أي حالة تشغيلية معتمدة مختلفة عبر طلب تعديل يقبله رئيس القسم، أو عبر تصحيح إداري مخول بعد القفل. ترفض كتابة الحالة نفسها كحدث جديد وأي تغيير مباشر خارج المسارين، ولا يؤثر إرجاع الإدخال للتصحيح في الحالة وفق D-155.
- **قيم حالة الفيزا**: القيم الوحيدة هي `submitted` و`under_review` و`issued` و`rejected` و`rejected_non_refundable` و`cancelled`. لا تدخل `pending_manager` أو `approved` في المخطط الجديد؛ انتظار الرئيس محفوظ في كيان المراجعة المستقل وفق D-150.
- **جولة تصحيح طلب الفيزا الجديد**: سجل مستقل له حالة وسبب ورئيس قسم وموظف وأوقات الدورة، وترتبط به سجلات الحقول المحددة وقيمها السابقة والمقترحة وملاحظاتها. يسمح بقيد فعلي واحد فقط لكل طلب، ويعود السجل نفسه للرئيس بعد إعادة التقديم. أي خطأ لاحق ينشئ جولة جديدة بعد إغلاق السابقة، مع بقاء التاريخ كاملاً ومنع تكرار الأفعال وفق D-142.
- **طلب تعديل الفيزا ونسخه**: سجل مراجعة واحد فعال لكل طلب، وله نسخ مقترحة متعاقبة وحقول متغيرة بقيم قبل وبعد. لا تتبدل النسخة المعتمدة قبل قبول رئيس القسم؛ يطبق القبول النسخة كاملة ويغلق المراجعة، بينما يعيد الرفض الطلب نفسه للموظف بنسخة تصحيح جديدة. بعد نجاح الإرسال المالي تقفل النسخة التجارية، ولا يغيرها إلا تصحيح إداري مسبب بنسخة وبصمة تزامن. يرتبط التصحيح بإشعار مالي من نوع `administrative_correction` وبالإرسال السابق، ولا يمثل طلباً جديداً وفق D-143.
- **حارس مراجعة الفيزا النشطة**: يبقى كيان جولة التصحيح منفصلاً عن كيان طلب التعديل، ويستخدم جدول حارس بصف واحد لكل `visa_request_id` ومرجعين صريحين اختياريين؛ `CHECK` يفرض واحداً فقط، وFK يثبت وجوده وتبعيته للطلب. ينشأ الحارس والمراجعة ويغلقان ذرياً؛ يرفض تعارض المفتاح فتح مراجعة ثانية متزامنة. يحذف الحارس عند الإغلاق فقط، ويبقى تاريخ المراجعة. تستعمل مرفقات الفيزا سياقاً ومرجعاً صريحاً للجولة أو المقترح بدلاً من معرف متعدد المعاني وفق D-195؛ إثبات القيود مؤجل لبيئة الاختبار قبل migrations.
- **إشعار مراجعة الفيزا وحجز معالجتها**: لكل حدث تقديم أو إعادة تقديم مفتاح إشعار فريد ومجموعة مستلمين من رؤساء القسم المخولين. قراءة مستلم لا تلغي رؤية الآخرين. يحفظ حجز المعالجة الرئيس والوقت وبصمة النسخة، ويمنع قفل ذري قرارين متزامنين مع إبقاء الرؤية لبقية الرؤساء وفق D-165.
- **إبطال وأرشفة طلب الفيزا**: الإبطال حدث تجاري إضافة فقط بسبب ومنفذ ووقت، ويغلق المراجعة النشطة ويحرر حارسها ذرّياً؛ وعند وجود تسليم مالي سابق ينشئ إشعار `void` مرتبطاً به. الأرشفة حالة عرض مستقلة مؤرخة وقابلة للعكس ولا تمس القرار أو المالية، وتمنع أثناء وجود حارس مراجعة نشط وفق D-158.
- **لحظة قفل نسخة الفيزا**: يقع القفل عند اعتماد التعديل وتطبيق النسخة في المعاملة نفسها، لا عند نجاح البريد. حالات الإرسال لا تعيد فتح النسخة. بعد `failed_attention` يبقى إجراء إعادة الإرسال على الإشعار نفسه، أو يسمح بتصحيح إداري يوسم الإشعار المتعثر القديم `superseded_by_correction` ويربطه بإشعار التصحيح الجديد، لمنع إرسال نسخة قديمة لاحقاً وفق D-152.
- **نطاق التصحيح الإداري بعد القفل**: يسمح بتغيير جميع البيانات التشغيلية، ومنها المسافرون والمورد والمال والحالة والمرفقات، ضمن نسخة بديلة صحيحة بالكامل وبسبب إلزامي. يحظر على طبقة المجال والقاعدة تغيير معرف الطلب ومنشئه وقسم إنشائه وهوية محاولة إنشائه أو محو التاريخ والنسخ السابقة. أي تغيير في محتوى سبق إرساله إلى المالية يطلق إشعار تصحيح مرتبطاً بالسابق وفق D-144.
- **فروق إشعار التعديل والتصحيح**: تحفظ حمولة الإشعار نوع المسار ولقطة الحقول المتغيرة بقيم قبل وبعد، ومنها الحالة، مع السبب والمنفذ والوقت ومرجع النسخة والإشعار السابق. تبنى المقارنة من النسخ المحفوظة ولا تقبل كنص حر قابل للتلاعب، وفق D-157.
- **تصحيح العملة**: العملة والمبالغ حقول صريحة في النسخة، ولا يوجد سعر صرف أو تحويل ضمني. يمكن لنسخة التعديل تغيير العملة وحدها مع إبقاء البيع والتكلفة كما هما بعد تأكيد، أو تغييرها صراحةً؛ ويظل الربح قيمة مشتقة من المبالغ المسجلة وفق D-160.
- **نطاق حقول مراجعات الفيزا**: تحفظ الحقول المسموحة لكل نوع مراجعة في سياسة مجال صريحة، لا في قائمة واجهة قابلة للتجاوز. إرجاع الطلب يقيد الموظف بالحقول المحددة من مدخلاته، وطلب التعديل يغطي الحقول التشغيلية المعتمدة، والتصحيح الإداري يغطيها كلها مع حماية الهوية والتاريخ. الربح مشتق من البيع والتكلفة ولا يقبل كقيمة مكتوبة من المستخدم وفق D-162.
- **الإشعار المالي ومحاولات التسليم**: سجل إشعار واحد ثابت لكل حدث تجاري ونسخة، وله نوع وحالة وحمولة موثقة، وترتبط به محاولات إرسال إضافة فقط. إعادة الإرسال تنشئ محاولة جديدة للإشعار نفسه ولا تنشئ إشعاراً أو طلباً جديداً، ويظهر في عنوانها ومحتواها أنها إعادة إرسال مع المعرف العام ونوع الحدث الأصلي. تغير البيانات ينشئ إشعار تصحيح مستقلاً لا إعادة إرسال. تستخدم هوية فريدة للحدث وقيداً يمنعان التكرار، وينتقل الفشل المستنفد إلى `failed_attention` وفق D-145.
- **مستلمو الإشعار المالي**: ترتبط بالإشعار لقطة مستلمين لا تتغير بتعديل الإعدادات لاحقاً، ولكل مستلم حالة تسليم ومحاولاته. تشتق حالة الإشعار: `delivered` عند نجاح الجميع و`partial` عند نجاح بعضهم، وتختار الإعادة المستلمين الذين لم ينجحوا فقط. يمنع قيد فريد تكرار المستلم داخل لقطة الإشعار وفق D-156.
- **سياسة محاولة الإشعار المالي**: جدولة افتراضية لثلاث محاولات: فورية، وبعد دقيقتين، وبعد عشر دقائق من الفشل السابق. تحفظ كل محاولة وموعدها ونتيجتها، ويمنع قفل ذري تشغيل محاولتين معاً. بعد الاستنفاد ينتقل الإشعار إلى `failed_attention`، وتضيف الإعادة اليدوية محاولة على السجل نفسه. عند النجاح يصبح `delivered` ويغلق تنبيه الفشل. السياسة إعداد تشغيلي مؤرخ على مستوى الشركة وفق D-146.
- **شمول سياسة التسليم**: تستخدم أنواع `standard` و`approved_change` و`administrative_correction` و`void` دورة المحاولات وحالات المستلمين ومنع التكرار وزر الإعادة نفسها؛ لا ينشئ اختلاف النوع مسار تسليم أقل حماية وفق D-164.
- **مرفق الفيزا**: سجل وصفي يشير إلى ملف في تخزين خاص، ويرتبط بطلب ونسخة محددة. يحفظ الاسم الآمن والأصلي والنوع والحجم والبصمة والحالة والمالك وأوقات الفحص والإزالة، ولا يخزن المحتوى الثنائي في القاعدة. الحالات تشمل `pending_scan` و`available` و`quarantined` و`removed`. الحد عشرة ملفات للنسخة و10MB للملف، والأنواع JPG وPNG وWEBP وPDF. ترتبط لقطة مرفقات مستقلة بكل إشعار مالي كي تبقى النسخة المرسلة ثابتة وفق D-147.
- **عدد وسلامة مرفقات الفيزا**: يحتسب الحد على الحالات الفعالة في النسخة الحالية فقط، ولا تستهلك السجلات `removed` أو المستبدلة خانة مع بقائها تاريخياً. مهمة أسبوعية تقارن البصمة بالمحتوى المخزن؛ الاختلاف أو الفقد يوقف الإتاحة وينشئ تنبيهاً مدققاً وفق D-168. تحدد حزمة المخطط التنفيذي قيد MariaDB المتوافق واختبارات التزامن.
- **بوابة جاهزية مرفقات الفيزا**: تحفظ حالة تجهيز الطلب ونتيجة كل ملف، ولا يصبح جاهزاً للمراجعة أو المالية حتى تنتهي جميع الفحوص ويوجد ملف `available` واحد على الأقل. الملفات المعلقة أو المحجورة لا تدخل لقطة المالية. يظل الطلب محفوظاً عند الفشل ليستبدل الموظف الملف، وتستهلك الواجهة الحالة بتحديث دوري ومؤشر صادق بلا نسبة مصطنعة وفق D-163.
- **لا أرشيف مستقل بعد الإصدار**: لا ينقل جدول `visa_issue_archives` القديم ولا يضاف مسار رفع جديد بعد حالة `issued` في النسخة الأولى وفق D-151.
- **فهارس الفيزا**: فريدة للمعرف العام وهوية محاولة الإنشاء؛ ومركبة للمنشئ والتاريخ، والقسم والحالة والتاريخ، وحالة المراجعة ووقت التقديم، وحالة المالية وموعد المحاولة؛ وفهرس على رقم الجواز الموحد. يضاف مفتاح ثابت إلى ترتيب القوائم لمنع تحرك الصفوف بين صفحات متساوية الوقت. لا يفهرس حقل بلا استعلام موثق وقياس وفق D-148.
- **معرف الفيزا العام**: يحفظ الطلب مفتاحاً عاماً فريداً غير قابل للتغيير بصيغة عرض `VIS-` مع رقم تسلسلي عالمي، منفصلاً عن المفتاح الداخلي. لا يعاد استخدامه أو تصفيره سنوياً ويستخدم في كل المراجع الخارجية وفق D-166.
- **مفاتيح أوامر الفيزا**: تحفظ هوية المحاولة ونطاق المستخدم ونوع الأمر ومرجع السجل وبصمة الحمولة ومرجع النتيجة بقيود فريدة مناسبة. إعادة الأمر المطابق تعيد النتيجة السابقة، وتعارض الحمولة خطأ، ويقترن تنفيذ الأمر وحفظ نتيجته بمعاملة واحدة وفق D-167.
- **دليل خدمات الفيزا**: جداول مستقلة للدول وأنواع الفيزا والخدمات والموردين، مع أسماء عرض وترتيب وحالة تفعيل ومنع حذف بعد الاستخدام. يرتبط النوع والخدمة بالدولة، ويبقى المورد مستقلاً. تحفظ أعمدة اسم موحد للمقارنة وتفرض قيود فريدة تمنع تكرار الدولة عالمياً والنوع أو الخدمة داخل الدولة والمورد ضمن قائمته. لا ينقل عنصر مستخدم بين الدول، وتمنع التبعيات تعطيل دولة ذات عناصر فعالة. يحفظ الطلب المرجع ولقطة الاسم وقت الاستخدام وفق D-149.
- **متطلب مسار النقل للخدمة**: يحمل سجل خدمة الفيزا `requires_transport_route` كقيمة صريحة مدققة، ويحفظ الطلب ونسخه لقطة منها. تتحقق القاعدة والخادم من وجود حقول المسار عند تفعيلها وغيابها عند تعطيلها، ولا يستنتج السلوك من الاسم أو الفئة وفق D-159.
- لا يضاف حقل فئة خدمة في النسخة الأولى لعدم وجود قاعدة عمل تستخدمه؛ يبقى علَم مسار النقل هو السلوك المطلوب، ويعاد فتح التصنيف عند حاجة موثقة وفق D-168.

1. أُغلقت حقول الفيزا في `VISA_WORKFLOW_SPEC.md`، وأغلق D-072 الفصل بين حالة دفع الحجز ونوع العميل، وأبقى D-073 اسم المسافر حقلاً نصياً واحداً مع أعداد الفئات وعرض مالي لا يختلق أسعار أفراد.
2. هل نقطة البداية طلب أو تذكرة خدمة مباشرة دائماً؟
3. أُغلقت محاور حالة الفيزا والحجوزات. في الحجوزات ثبت أن القيم الخمس أنواع عمليات لا حالات، واعتمد D-074 بقاء كل عملية سجلاً مستقلاً بلا علاقة أصل إلزامية، واعتمد D-077 تصحيح رئيس القسم وإعادة إرسال المالية المتعثرة للتذاكر والنقل.
4. ما البيانات الحساسة ومن يستطيع الوصول إليها؟
5. جُردت الحقول المشتركة والخاصة في `../01-planning/RESERVATIONS_WORKFLOW_SPEC.md`، واعتمدت القرارات D-072 إلى D-077 وأُغلقت أسئلتها الوظيفية؛ تنتقل المواصفة إلى تصميم الجداول والقيود والفهارس لاحقاً.
6. يُشتق `work_date` للدوام وفق يوم يبدأ الساعة السادسة صباحاً بتوقيت دمشق بموجب D-044، ولا يصح اشتقاقه من تاريخ الإنشاء أو UTC وحدهما؛ يجب أن يُخزن كعمود صريح قابلاً للفهرسة مع الاحتفاظ بوقت الحدث الأصلي.
7. ما الإعدادات التي تحتاج تاريخ سريان ونسخة قاعدة تشغيل، وما السجل الذي يجب أن يحتفظ بمرجع النسخة التي طُبقت عليه؟

أُغلق قرارا الملكية والعملات: يعتمد السجل على منشئ واحد ثابت وفق D-033، وتبقى المبالغ بعملتها مع تجميع منفصل حسب العملة وفق D-034. واعتمد D-035 أن للموظف قسماً حالياً واحداً قابلاً للتغيير مع بقاء الحساب، وأن السجل يحتفظ بقسم إنشائه للتقارير؛ يكمل الموظف السجلات المفتوحة القديمة حتى إغلاقها ثم يصل إليها للقراءة فقط. رئيس القسم يطلب النقل وHR أو الـOwner ينفذه، ويبقى شكل التأريخ التنفيذي بحاجة تصميم لاحق.

## ملاحظة

لن تُكتب migrations أو جداول نهائية قبل اعتماد المصطلحات ودورة العمل والصلاحيات.

## قواعد سلامة البيانات المعتمدة

- كل تغيير في بنية قاعدة البيانات يُنفذ عبر migrations محفوظة مع الكود.
- لا تُحفظ المرفقات داخل مجلد إصدار مؤقت قد يُستبدل أثناء النشر.
- تؤخذ نسخة قابلة للاستعادة قبل migration إنتاجية قد تغير البيانات أو البنية.
- لا يُعتبر النسخ الاحتياطي صالحاً حتى تنجح استعادته في بيئة منفصلة.
- Docker، إن استُخدم، لا يخزن البيانات الدائمة داخل طبقة الحاوية القابلة للحذف.
- تحفظ بيانات المرفق ومساره ونوعه وحجمه وتحقق سلامته، ويطبق حد 10MB للملف الواحد على مستوى التطبيق.
- العلاقة بين الطلب أو التذكرة والمرفقات هي واحد إلى متعدد، لتغطية التذكرة وإشعار الحوالة وغيرهما دون استبدال ملف بآخر.
- لا ينشأ جدول عملاء مركزي في النسخة الأولى؛ تحفظ بيانات العميل اللازمة داخل سجل الوحدة مع قبول التكرار بين الطلبات والتذاكر.
- تحفظ وجهات إشعار المالية وإرسالياتها ومحاولاتها كسجلات مستقلة، من دون اشتراط مستخدم مالي مسجل في النسخة الأولى.
- يقيد كل طلب أو تذكرة بعشرة مرفقات كحد أقصى، و10MB لكل ملف، وبأنواع JPG وJPEG وPNG وWEBP وPDF في النسخة الأولى. تحفظ نتيجة فحص المحتوى والبرمجيات الخبيثة وحالة الحجر قبل الإتاحة وفق D-059.
- تحفظ القيم المالية على سجل العمل نفسه؛ يستطيع منشئ السجل ورئيس قسمه والـOwner رؤيتها، وتبقى التقارير المجمعة للرئيس والـOwner.

## قواعد تقنية معتمدة لاستراتيجية قاعدة البيانات

- قاعدة واحدة مستقلة للـCRM، مع فصل الوحدات منطقياً وعدم ربطها بقواعد الأنظمة الحالية.
- InnoDB وutf8mb4 ومفاتيح خارجية وفهارس مركبة حسب استعلامات الصلاحية والتقارير.
- DECIMAL للأموال مع رمز عملة صريح، وتخزين الوقت بـUTC.
- مفاتيح فريدة لمنع الإدخال والإرسال المكرر، وAudit Log للأفعال الحساسة.
- عدم حذف سجلات العمل نهائياً، واستخدام الإلغاء أو الأرشفة مع حفظ التاريخ.
- يحفظ الإبطال والأرشفة كحالتين منفصلتين مع السبب والمنفذ والتاريخ؛ لا تخفي الأرشفة السجل عن البحث والتقارير.
- تحفظ التقارير نسبة السجل إلى القسم والدور وقت الحدث، وتسجل تصحيحات الفترات المغلقة كفروق مؤرخة مرتبطة بالسجل الأصلي لا كإعادة كتابة للماضي.

التفاصيل في `DATABASE_STRATEGY.md`. الاستراتيجية معتمدة، والمحرك وإصداره تم التحقق منهما واعتمادهما: `MariaDB 10.11.18` بموجب D-026. تُنشأ القاعدة والجداول بترميز `utf8mb4` صراحةً لأن الترميز الافتراضي الظاهر للخادم `latin1`.

## قواعد سلامة مقترحة أضافتها جولة T-001

الحالة: `مقترح`

مستخلصة من سلوك مثبت في الأنظمة الحالية، إيجابياً كان أم سلبياً. الأدلة في `../01-planning/LEGACY_EVIDENCE_T001.md`.

1. **لا يُنشأ أي جدول في وقت التشغيل.** كل جدول يأتي من migration محفوظة مع الكود. نظام الحجوزات ينشئ جدول سجل التصحيح عند أول استخدام، فصار مخططه المكتوب لا يصف قاعدته الفعلية.
2. **ملف المخطط ليس توثيقاً بل مصدراً.** أي جدول غير قابل لإعادة الإنشاء من migrations يُعتبر ديناً تقنياً لا حالة مقبولة.
3. **قواعد التنافي المالي تُنفَّذ كقيود في القاعدة.** مثالها المثبت: حالة الاسترداد تُلزم أن تكون قيم البيع صفراً، وحالة الإصدار تُلزم أن تكون قيم الاسترداد صفراً. التحقق في الواجهة وحدها لا يمنع بيانات فاسدة تدخل من مسار آخر.
4. **لا نص حر يحلّ محل مفتاح لكيان له جدول.** نظام الحجوزات يحفظ اسم المورد نصاً رغم وجود جدول موردين، فصار التجميع حسب المورد غير موثوق. هذا هو النمط الممنوع.
   **استثناء مشروع يجب عدم منعه بالخطأ**: نظام الفيزا يستخدم `supplier_id` من قائمة مضبوطة **أو** `custom_supplier_name` عند غياب المورد من القائمة، أحدهما لا كلاهما. هذا ليس نصاً حراً بديلاً عن المفتاح، بل مخرج معلن ومحدود لقائمة مضبوطة، وهو احتياج تشغيلي حقيقي. القاعدة إذاً: **مفتاح خارجي دائماً حيثما وُجد الكيان، ومخرج نصي صريح ومحدود ومرئي في التقارير كفئة مستقلة عند عدم وجوده — لا حقل نصي موازٍ للمفتاح يمكن أن يتباعد عنه.**
5. **كل قيمة مالية تقترن بعملتها على السطر نفسه.** العملة ليست إعداداً عاماً للنظام ولا للقسم.
6. **مفتاح منع التكرار يُصمم مع النموذج لا بعده.** لكل عملية إنشاء أو تصحيح أو حركة دوام مفتاح محاولة فريد ضمن نطاق المستخدم والفعل، ولكل إرسالية مفتاح هوية حدث، ولكل أمر قادم من جهاز خارجي مفتاح أمر فريد. يحفظ النظام بصمة المحتوى ومرجع النتيجة؛ استعمال المفتاح نفسه مع محتوى مختلف خطأ صريح، واستعماله مع المحتوى نفسه يعيد النتيجة السابقة.
7. **حالات الاسترداد تمنع الخلط بين المجالين.** رفض الفيزا القابل للاسترداد يحتفظ بقيم البيع والتكلفة القديمة والجديدة والربح المشتق، أما استرداد التذكرة فيحتفظ بالمعاد للعميل والمرتجع من المورد والنتيجة المشتقة. لا يعاد استعمال الحقول نفسها بمعنيين.
8. **الحالات المشتقة لا تُخزن مكررة.** ساعات الدوام تُشتق من سجل الحركات، ولا تُخزن كأرقام مجمّعة يمكن أن تتعارض مع مصدرها.
9. **الحقول شديدة الحساسية تُعامل بحذر مضاعف.** رقم الجواز موجود في الفيزا وغير موجود في الحجوزات؛ لا يُنسخ إلى وحدة لا تحتاجه.
10. **الحذف المنطقي للمرفق لا الحذف الفعلي.** يُحفظ من أزاله ومتى، على نمط جدول مرفقات الفيزا.
10. **رمز الحساب فريد ودائم.** يستخدم الموظف ورئيس القسم نمط `CR-`، ويستخدم HR نمط `HR-` والـOwner نمط `OWN-`، مع رقم تسلسلي يبدأ بأربعة منازل لكل نمط. لا يتغير `CR-` عند الترقية بين موظف ورئيس قسم، ولا يُشتق الرمز من القسم ولا يعاد استخدامه بعد إيقاف الحساب، ولا تعتمد الصلاحيات على السابقة.
11. **لا توجد كلمة مرور قابلة للاسترجاع.** يحفظ حساب الموظف نتيجة تجزئة أحادية الاتجاه لكلمة المرور وحالة إجبار التغيير فقط؛ لا يحفظ النص الأصلي أو نسخة مشفرة قابلة للفك، ولا تحفظ مفاتيح التكامل في جداول المجال.
12. **الجلسات قابلة للرؤية والإبطال.** تحفظ بيانات تشغيلية آمنة لازمة لعرض اسم الجهاز والمتصفح أو النظام وIP ووقت الدخول وآخر نشاط والانتهاء، من دون كشف رمز الجلسة نفسه. يرتبط الإبطال بالمستخدم والجلسة وسببه ومن نفذه، ويطبق حد جهازين وحد 12 ساعة.
