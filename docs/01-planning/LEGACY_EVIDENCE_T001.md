# أدلة الأنظمة الحالية — جولة التخطيط T-001

الحالة: `مرجع قرائي موثق بالأدلة — لا يتحول إلى قرار قبل اعتماد صاحب المشروع`

## الغرض

يوثق هذا الملف ما شوهد فعلياً داخل `D:\visa` و`D:\RES` و`D:\دوام` أثناء المهمة `T-001`، مع مسار الملف أو اسم الجدول والعمود لكل ملاحظة. هدفه أن تُبنى قرارات CRM على السلوك الحقيقي للأنظمة لا على وصفها في التوثيق.

`EXISTING_WORKFLOW_DISCOVERY.md` يبقى الملخص التدفقي. هذا الملف هو طبقة الأدلة التفصيلية تحته.

## قواعد القراءة

- القراءة فقط؛ لم يُعدل أي ملف أو جدول أو إعداد في الأنظمة الثلاثة.
- لم تُنسخ أي كلمة مرور أو مفتاح أو بيانات شخصية إلى هذا الملف؛ تُذكر المواقع فقط.
- عند اختلاف التوثيق عن الكود أو المخطط، يُعتمد الكود والمخطط كواقع، ويُسجل الاختلاف صراحةً.

## 1. الهوية والمصادقة — ثلاثة مخازن مختلفة

| النظام | جدول الهوية | طريقة الدخول | الأدوار الموجودة | الأقسام |
|---|---|---|---|---|
| الفيزا | `users` (`docs/visa_schema.sql:7`) | بريد وكلمة مرور مُعمّاة | `ENUM('admin','employee','finance')` | لا يوجد جدول أقسام |
| الحجوزات | `users` (`database/schema.sql:7`) | بريد وكلمة مرور مُعمّاة | `ENUM('admin','employee')` | لا يوجد جدول أقسام |
| الدوام | `employees` + `departments` | **رمز الموظف فقط بلا كلمة مرور** (`index.php:21-29`) | `employee` أو `hr` (`manage-employees.php:45`) | يوجد `departments` وربط `employees.department_id` |

ملاحظات مؤثرة:

1. **الدوام لا يستخدم كلمة مرور إطلاقاً.** `index.php` يبحث عن الموظف بـ`employee_code` فقط ثم يفتح الجلسة حاملةً دوره. من يعرف رمز موظف يستطيع تسجيل حضوره وانصرافه ورؤية بياناته، ومن يعرف رمز حساب HR يصل إلى شاشات HR التي تثق بالجلسة (`hr-dashboard.php`).
   **والأسوأ**: واجهة الجوال تكرر الضعف نفسه وتزيد عليه. `api/mobile/v1/login.php` يقبل `employee_code` وحده — لا كلمة مرور ولا عامل ثانٍ — ثم يصدر **رمز حامل طويل الأجل** يُخزن في `mobile_auth_tokens` بصلاحية أيام (`api/mobile/v1/mobile-api-lib.php`). أي أن معرفة رمز موظف واحد تكفي للحصول على وصول مستمر لا لجلسة عابرة.
2. رموز الموظفين متسلسلة ويمكن تخمينها: `manage-employees.php:95` يولّد `EMP-` مع رقم السجل بأربع خانات.
3. صيغ الرموز مختلفة بين الأنظمة: `ADM-001` في الفيزا والحجوزات، و`EMP-0001` في الدوام؛ لا يوجد مفتاح موظف موحد بين الأنظمة الثلاثة.
4. جدول `departments` موجود في نظام الدوام وحده. مفهوم «القسم» في الفيزا والحجوزات غير موجود أصلاً؛ فصل الأقسام في CRM بناء جديد لا نقل.
5. الفيزا يعرّف دور `finance` في مخطط الجدول، بينما قرار CRM المعتمد D-020 يجعل المالية مستلم إشعارات بلا حساب. لا تعارض في القرار، لكن يجب ألا يُستشهد بالنظام القديم كدليل على غياب دور مالي.

## 2. طلب الفيزا — الحالات والملكية

المصدر: `docs/visa_schema.sql` و`docs/DOMAIN.md` و`employee/*.php` و`admin/*.php`.

### الحالات الفعلية

`visa_requests.status ENUM('submitted','under_review','pending_manager','approved','rejected','rejected_non_refundable','issued','cancelled')`

`docs/DOMAIN.md` يوضح أن:

- `submitted` هي الحالة الوحيدة المسموحة لطلب جديد.
- `pending_manager` و`approved` موجودتان في الـENUM ولهما تسميات، **لكن لا يكتبهما أي مسار كود**؛ تُعامل كمحجوزتين لا كجزء من التدفق.
- بقية الحالات لا تُكتب إلا عبر **طلب تعديل معتمد**؛ الموظف لا يغيّر حالة طلبه مباشرة.
- صفحة الموظف تنشئ `visa_change_requests` بحالة اعتماد `pending`، بينما `admin/process_change.php` وحده يطبق الحالة الجديدة على `visa_requests` عند الموافقة؛ لذلك «طلب التعديل» ليس تعديل السجل نفسه.
- كلمة «معتمد» فخّ لغوي: الاعتماد يخص طلب التعديل لا حالة الطلب.
- أسماء بديلة تُطبّع عند الإدخال: `released` تصبح `issued`، و`re-order` تصبح `under_review`، و`canceled` تصبح `cancelled`.

### الملكية — نقطة غموض يجب حسمها في CRM

`visa_requests` يحمل حقلين مختلفين للموظف:

- `submitted_by_user_id`: من أنشأ الطلب. هو **مرشّح الملكية الفعلي**؛ كل استعلامات الموظف تصفّي عليه (`employee/dashboard.php:30,56,84`، `employee/reports.php:314`، وفحص الملكية في `employee/change_request.php:63-71`).
- `receiving_employee_id`: الموظف المستلم للطلب، حقل عمل مستقل يُدخل في النموذج (`employee/new_request.php:452`).

في الحجوزات لا يوجد إلا `tickets.created_by`، ويوجد إضافة إلى ذلك `sales_employee_name` كنص حر غير مرتبط بجدول المستخدمين (`database/schema.sql:47`)؛ ويُملأ الحقلان من المستخدم المسجّل نفسه عند الإنشاء (`employee/save_ticket.php`)، فيتطابقان ابتداءً ولا شيء يضمن بقاءهما متطابقين بعد أي تصحيح لاحق.

**تحديد دقيق**: النظامان **يتفقان** فعلياً على أن رؤية الموظف مبنية على المُنشئ — لوحة موظف الفيزا تصفّي على `submitted_by_user_id`، وقائمة موظف الحجوزات على `created_by` (`employee/my_tickets.php`). و`CONTEXT.md` في CRM يعرّف الموظف بأنه «يرى السجلات التي أنشأها»، أي أن التعريف الافتراضي موجود.

الأثر على CRM: السؤال المفتوح ليس «ما تعريف الملكية» بل هو أضيق من ذلك:

1. ما سلطة الموظف المستلم أو المسؤول، إن أبقينا المفهوم أصلاً؟ الحقل موجود اليوم في الفيزا ولا يمنح صاحبه أي رؤية.
2. هل يُنقل سجل من موظف إلى آخر في العمل اليومي؟ لم يُرصد في أي من النظامين مسار لنقل الملكية، فالافتراض الافتراضي «لا».

التفصيل والبدائل في `../02-architecture/adr/0005-record-ownership-and-visibility.md`.

### منع التكرار والمرفقات والتصحيح

- `visa_requests.submission_key CHAR(48) UNIQUE`: مفتاح يجعل الإرسال المكرر للنموذج ينتج طلباً واحداً (`employee/new_request.php:188`).
- `visa_attachments` يحفظ `checksum_sha256` و`size_bytes` و`mime_type`، ويستخدم حذفاً منطقياً عبر `is_active` و`removed_at` و`removed_by` بدل الحذف النهائي.
- `visa_locked_request_corrections` يحفظ `version_no` و`before_snapshot` و`after_snapshot` و`changed_fields_json` مع مفتاح فريد `(visa_request_id, version_no)`؛ التصحيح إصدار جديد لا استبدال (`docs/adr/0004-corrections-are-versions.md`).
- طلب التعديل يحمل `approval_token_hash` و`token_expires_at`: أي أن الاعتماد يتم عبر رابط موقّع ينتهي صلاحيته يصل بالبريد، وليس فقط من داخل النظام. **هذه آلية لا تذكرها خطة CRM إطلاقاً.**

### إرسال المالية

- `email_dispatch_logs.event_id VARCHAR(120) UNIQUE`: مفتاح هوية للحدث يمنع احتساب إعادة المحاولة كحدث ثانٍ.
- `finance_mail_status ENUM('not_sent','queued','partial','sent','failed','delivered')` مع `finance_mail_batch_key` على كل من `visa_change_requests` و`visa_locked_request_corrections`.
- `docs/adr/0003-finance-notification-outbox.md`: الاعتماد والإشعار خطوتان منفصلتان؛ الإرسال داخل معاملة الاعتماد مرفوض صراحةً لأن فشل البريد سيُرجع قراراً تجارياً صحيحاً أو يترك المالية بلا علم.

## 3. تذكرة الحجوزات والنقل البري

المصدر: `database/schema.sql` و`reservations_upload_pack/**`.

### التذكرة

- `tickets.ticket_status ENUM('issued','change','full_refund','partial_refund','split')`.
- `result_amount` و`result_type` أعمدة محسوبة `STORED`: التذكرة العادية تحسب البيع ناقص التكلفة، وتذكرة الاسترداد تحسب المرتجع من المورد ناقص المعاد للعميل.
- قيد `CHECK` يمنع خلط الحقلين: حالات الاسترداد تلزم أن يكون البيع والتكلفة صفراً، وحالات الإصدار والتعديل والتقسيم تلزم أن تكون قيم الاسترداد صفراً. **قاعدة عمل قوية يجب نقلها إلى CRM كقيد لا كتحقق واجهة فقط.**
- `ticket_passenger_fares` يفصل الأسعار حسب `adult/child/infant` بمفتاح فريد `(ticket_id, passenger_type)`.
- `tickets.supplier_name` نص حر رغم وجود جدول `suppliers`؛ تطبيع غير مكتمل يجب عدم تكراره في CRM.
- لا يوجد رقم جواز على التذكرة، بل `passenger_name` فقط. ملف البيانات الشخصية في الحجوزات أخف من الفيزا.

### النقل البري — حيث يخالف الواقع التوثيق

- جدول `ground_transfers` **موجود في الإنتاج وغير موجود في** `RES/database/schema.sql`. دليله: `database/customer_profile_columns_migration.sql` يعدّله، و`reservations_upload_pack/employee/save_ground_transfer.php:97-124` يكتب فيه.
- أعمدته المرصودة من عبارة الإدراج: `entry_id, created_by, payment_status, customer_type, cash_location, agent_rep_name, customer_name, passenger_name, sales_employee_name, currency, supplier_name, origin_location, destination_location, trip_datetime, notes, total_sale_amount, total_cost_amount, reminder_offset_hours`.
- `reminder_offset_hours`: تذكير مجدول قبل موعد الرحلة. **ميزة تشغيلية لا تظهر في خطة CRM.**
- خطوة «تأكيد الوصول» أُلغيت: `employee/confirm_ground_arrival.php` صار يعرض رسالة صريحة بأن الخطوة لم تعد مطلوبة وأن النقل يذهب مباشرة إلى المالية. أي أن الدورة الحالية هي إنشاء ثم إرسال للمالية، بلا تأكيد وصول.
- توجد جهة استلام مالية منفصلة للنقل البري: `email_recipients.recipient_type` يشمل `ground_finance` إضافة إلى `finance`.
- في المقابل، **نظام الفيزا يحمل حقلي نقل خاصين به**: `visa_requests.transport_from` و`transport_to` (`visa/docs/patch_add_land_transport_fields.sql`). القرار D-025 أسند النقل البري إلى الحجوزات ولم يتناول هذين الحقلين.

### التصحيح والإرسال في الحجوزات

- `employee/save_ticket.php` يحفظ التذكرة أولاً، ثم يستدعي إرسال المالية مباشرة بعد نجاح الحفظ. صفحة تفاصيل الموظف للقراءة فقط ومقيدة بـ`created_by`، بينما صفحات التعديل والحفظ تحت `admin/` تشترط دور الأدمن.
- `ticket_correction_logs` **يُنشأ في وقت التشغيل** عبر `ensure_ticket_correction_logs_table()` (`admin/ticket_update.php:164,358`) وغير موجود في ملف المخطط.
- التصحيح يشترط مرفقاً واحداً على الأقل (`admin/ticket_update.php:291`).
- إرسال المالية يتم داخل طلب الحفظ نفسه في الحجوزات (`employee/save_ground_transfer.php:126`، و`admin/ticket_update.php`)، بينما الفيزا يستخدم Outbox متتبعاً. **النظامان يتناقضان في نمط الإرسال**، وقرار CRM المعتمد D-027 يتبنى نمط الفيزا وهو الأصح.
- تتبع الحجوزات أضعف: `tickets.sent_to_finance` علم بسيط مع `finance_dispatch_logs`، ولا يوجد مفتاح هوية للحدث يمنع الازدواج كما في `email_dispatch_logs.event_id`.

## 4. الدوام — قواعد العمل الحقيقية

المصدر: `attendance-state.php` و`config.php` و`action.php` و`checkpoint-action.php` و`my-leaves.php` و`api/mobile/v1/**`.

### يوم الدوام ليس اليوم التقويمي

- `APP_WORKDAY_START_HOUR = 6` في `config.php`.
- `attendanceWorkdayBounds()` في `attendance-state.php:5-19`: اليوم يبدأ الساعة السادسة وينتهي بعد أربع وعشرين ساعة؛ الحركة قبل السادسة تُنسب إلى اليوم السابق.
- الأثر على CRM: كل تقرير دوام وكل فهرس `(employee_id, work_date)` يجب أن يبني `work_date` على هذه القاعدة لا على `DATE(created_at)`، وإلا اختلفت أرقام CRM عن النظام الحالي.

### الجلسات والورديات

- الجلسات مشتقة من سجل إضافة فقط: `attendance_logs(employee_id, action, action_time, created_at, shift_number)` بقيم `IN` و`OUT` (`action.php:66`).
- `shift_number = 1` دوام أساسي و`2` عمل إضافي؛ الإضافي لا يُحتسب دون نشاط سابق في الوردية الأولى (`has_shift_one_activity` في `attendance-state.php`).
- `ATTENDANCE_MAX_OPEN_SESSION_SECONDS` يساوي ست وثلاثين ساعة: الجلسة المفتوحة أطول من ذلك لا تُرحّل. قاعدة تعالج نسيان تسجيل الخروج.
- منع الازدواج على مستوى المنطق: أول `IN` غير مقابَل هو المعتمد عند تكرار الطلب من العميل.

### نقاط المتابعة الدورية

- `checkpoint-action.php:34,78`: الفاصل **أربع دقائق** مثبت في الكود لا في إعداد، والملاحظة إلزامية بحد 280 حرفاً، وتُخزن في `attendance_checkpoints` مع حالة في `attendance_checkpoint_states`.
- النقاط قابلة للتفعيل والإيقاف لكل وردية (`is_enabled` يبدأ صفراً).
- الأثر على التخطيط: عند التفعيل، هذا أعلى مصدر كتابات في اليوم بفارق كبير عن عشرين إلى خمسين تذكرة. `HOSTING_DISCOVERY.md` لم يحسبه.

### الإجازات

- الطلب يجب أن يسبق تاريخ الإجازة بأربع وعشرين ساعة على الأقل (`my-leaves.php:57`).
- يمنع طلبان لليوم نفسه بحالة `pending` أو `approved` (`my-leaves.php:68`).
- الحقول المرصودة: `leave_date, reason, status, hr_note, reviewed_at, created_at`، والحالات `pending` و`approved` و`rejected`.

### تطبيق الجوال والإشعارات — نظام فرعي كامل غائب عن خطة CRM

- تطبيق أندرويد أصلي: ملفا APK في جذر `D:\دوام`، ورابط `android-app` إلى مشروع Android Studio.
- مصادقة رموز مستقلة: `mobile_auth_tokens(selector, token_hash, device_name, expires_at, last_used_at, revoked_at)` في `mobile_api_schema.sql`.
- منع تكرار حركات الحضور من الجوال: `mobile_attendance_commands` بمفتاح فريد `(employee_id, command_id)` — إعادة المحاولة بعد انقطاع لا تنتج سجل `IN` أو `OUT` مكرراً.
- واجهات `api/mobile/v1/**` تكتب في `attendance_logs` نفسه الذي تكتب فيه الواجهة الويب.
- إشعارات Web Push: `push-subscribe.php` و`push_subscriptions` و`push_notification_logs` و`announcement_push_logs` و`shift_reminder_logs`، بمفاتيح VAPID في `config.php`.

### وحدات إدارية إضافية في الدوام

- إعلانات: `announcements` و`circulars.php`.
- ملفات داخلية بإصدارات وتحرير تعاوني: `admin_files` و`admin_file_folders` و`admin_file_versions` و`admin_file_edit_sessions`، مع تكامل OnlyOffice (`admin-files-onlyoffice.php` و`admin-file-onlyoffice-callback.php`).
- جلسات «تذكّرني»: `auth_remember_tokens`.

## 5. الأمان المرصود في الأنظمة الحالية

هذه ملاحظات على أنظمة قائمة خارج نطاق التعديل. تُرفع للعلم ولتفادي تكرارها في CRM، ولا يُنفذ فيها أي إصلاح ضمن هذه المهمة.

1. **الدوام بلا كلمة مرور** (`دوام/index.php`) كما ورد في القسم 1. أخطر ملاحظة أمنية مرصودة.
2. **أسرار داخل شجرة العمل**: `دوام/config.php` يحتوي بيانات اتصال قاعدة البيانات ومفتاح VAPID الخاص كنص صريح. لم تُنسخ القيم إلى أي ملف تخطيط. يُنصح باعتبارها مكشوفة وتغييرها ضمن مهمة مستقلة لأصحاب تلك الأنظمة.
3. **بيانات دخول موظفين كملفات**: `RES/team_credentials.csv` و`RES/employee_login_credentials.pdf` و`RES/employee_login_credentials.html` و`visa/docs/LOGIN_CREDENTIALS.txt`.
4. **تسرّب رؤية في بحث الفيزا**: `visa/employee/search_requests.php:16` يبني الاستعلام بـ`WHERE 1=1` بلا أي تصفية ملكية، ويعيد حتى 150 صفاً؛ كل موظف يستطيع البحث في أسماء العملاء وأرقام الجوازات لكل الطلبات.
   **تحديد دقيق**: التسرّب على مستوى **نتيجة البحث** لا على مستوى تفاصيل السجل. صفحة التفاصيل تفحص الملكية وترفض من ليس المُنشئ (`visa/admin/request_details.php:53`). لكن نتيجة البحث نفسها تعرض اسم العميل ورقم الجواز والحالة، وهذه بيانات شخصية كافية لاعتبار الأمر تسرّباً حقيقياً.
   الدرس لـCRM: **حماية صفحة التفاصيل وحدها لا تكفي**؛ فحص الصلاحية يجب أن يُطبَّق على استعلام القائمة نفسه. هذا هو السلوك الذي رفض القرار D-019 نقله، والدليل يؤكد صحة القرار.
5. جوانب إيجابية تستحق النقل: حماية CSRF مركزية عبر فحص `Origin` و`Referer` (`visa/docs/adr/0006-origin-header-csrf.md`)، ومنع تنفيذ السكربتات داخل مجلد الرفع (`RES/reservations_upload_pack/uploads/.htaccess`)، ومنع الوصول المباشر لمجلد المرفقات وتقديمها عبر سكربت يفحص الدور (`visa/.htaccess`)، وجدولا `security_events` و`security_alert_throttle` في النظامين.
6. تنبيه على قرار CRM: ADR-0006 في نظام الفيزا يقول إن فحص `Origin` وحده يرفض أي عميل لا يرسل الترويسة، مثل واجهة API أو Webhook. إذا اعتمد CRM لاحقاً تطبيق جوال أو تكامل طيران فلا يكفي هذا النمط وحده.

## 6. المرفقات — الأرقام الفعلية

| النظام | الحد المرصود للملف | العدد | الأنواع | التخزين |
|---|---|---|---|---|
| الفيزا | 8MB حسب `EXISTING_WORKFLOW_DISCOVERY.md` | حتى 10 | JPG و PNG و WEBP و PDF | خارج الوصول المباشر عبر قاعدة إعادة كتابة في `.htaccess`، وتقديم عبر `attachment_download.php` بعد فحص الدور |
| الحجوزات | 10MB | متعدد | PDF وصور وملفات Office وCSV وTXT | داخل `uploads/` مع `.htaccess` يعطل تنفيذ السكربتات |

قرار CRM D-023 هو عشرة ملفات و10MB وأربعة أنواع فقط. هذا **أضيق** من الحجوزات في الأنواع و**أوسع** من الفيزا في الحجم. الأثر التشغيلي: أي مرفق Office أو CSV يستخدمه قسم الحجوزات اليوم لن يكون مقبولاً في CRM؛ يحتاج تأكيداً من صاحب المشروع.

## 7. العملات — لا توجد قاعدة تجميع

| النظام | العملات المسموحة | طريقة النتيجة |
|---|---|---|
| الفيزا | `ENUM('USD','AED','JOD','SYP','IQD')` | `profit_amount` عمود محسوب داخل العملة نفسها |
| الحجوزات | `ENUM('USD','AED','SYP','IQD')` | `result_amount` عمود محسوب حسب الحالة داخل العملة نفسها |

لا يوجد في أي من النظامين جدول أسعار صرف ولا عملة أساس ولا تحويل.

النظامان يتعاملان مع هذا الغياب بطريقتين متناقضتين:

- **الحجوزات تفصل حسب العملة** في تقاريره الإدارية، وهو التصرف الصحيح في غياب سعر صرف.
- **الفيزا يجمع عبر العملات بلا تجميع حسب العملة**: تقرير الـCron ولوحة الموظف اليومية يستخدمان `SUM(sale_amount)` و`SUM(cost_amount)` و`SUM(profit_amount)` دون `GROUP BY currency_code` (`visa/cron/report_common.php`، و`visa/employee/dashboard.php`). الناتج رقم واحد يجمع عملات مختلفة، وهو **رقم بلا معنى**.

الأثر على CRM، بدقة:

- **رقم واحد مجمّع على مستوى الشركة عابر للعملات: محجوب فعلاً** بلا قرار عملة.
- تقارير مالية مفصولة حسب العملة: غير محجوبة، ويمكن بناؤها اليوم.
- مؤشرات الـOwner غير المالية: غير محجوبة إطلاقاً.
- **الأهم**: نمط الجمع بلا تجميع الموجود في الفيزا **يجب ألا يُنقل**، وهو الخطأ الذي يجب أن يمنعه قرار العملة صراحةً.

راجع القسم المخصص في `REQUIREMENTS.md` والمقترح `adr/0006-money-and-currency-model.md`.

## 8. التوقيت

- النظامان الفيزا والحجوزات يضبطان `SET time_zone = '+03:00'` في مخططيهما ويخزنان وقتاً محلياً.
- الدوام يستخدم `APP_TZ = 'Asia/Damascus'` ويخزن نصوص وقت محلية.
- قرار CRM في `DATABASE_STRATEGY.md` هو تخزين UTC وعرض بتوقيت دمشق. القرار سليم، لكنه يعني أن أي مقارنة مستقبلية بين أرقام CRM وأرقام الأنظمة القديمة تحتاج تحويلاً واعياً، وأن `work_date` للدوام يجب أن يُشتق بقاعدة الساعة السادسة بتوقيت دمشق لا بـUTC.

## 9. تعارضات بين توثيق الأنظمة القديمة وواقعها

| # | التوثيق يقول | المصدر يقول | الدليل |
|---|---|---|---|
| L-1 | `RES/database/schema.sql` هو مخطط النظام | لا يحتوي `ground_transfers` ولا `ticket_correction_logs` رغم استخدامهما في الإنتاج | `database/customer_profile_columns_migration.sql`، و`reservations_upload_pack/employee/save_ground_transfer.php:97`، و`admin/ticket_update.php:164` |
| L-2 | تدفق النقل البري يتضمن تأكيد وصول | الخطوة أُلغيت ويذهب النقل مباشرة إلى المالية | `reservations_upload_pack/employee/confirm_ground_arrival.php` |
| L-3 | حالات الفيزا ثمانٍ | حالتان منها لا يكتبهما أي كود | `visa/docs/DOMAIN.md` قسم مصفوفة الحالات |
| L-4 | نقاط متابعة الدوام «وفق الإعداد التشغيلي» | الفاصل أربع دقائق مثبت في الكود | `دوام/checkpoint-action.php:34,78` |

## 10. ما لم يُتحقق منه في هذه الجولة

1. لم تُفتح قواعد بيانات الأنظمة الثلاثة على الخادم؛ كل ما سبق مستخرج من ملفات المخطط والباتشات والكود في النسخ المحلية، وقد يختلف الخادم عنها.
2. لم تُقرأ شاشات التقارير سطراً بسطر؛ الاعتماد على وصف `EXISTING_WORKFLOW_DISCOVERY.md` لبنية التقارير وأعمدتها.
3. لم يُقرأ مشروع تطبيق أندرويد نفسه، بل واجهات `api/mobile/v1` ومخططها فقط.
4. لم تُقاس أحجام البيانات الحقيقية ولا عدد سجلات الحضور أو التذاكر في الإنتاج.
5. لم يُتحقق من إعدادات cPanel أو Cron أو JetBackup؛ تبقى بنود `HOSTING_DISCOVERY.md` المفتوحة كما هي.
6. لم تُراجع وحدة ملفات OnlyOffice في الدوام تفصيلاً؛ رُصد وجودها وجداولها فقط.
