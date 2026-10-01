# S-02-GIT1 — ترتيب الفروع وطلبات السحب

تاريخ الجرد: 2026-10-01. وافق المالك على دمج المراجع والناجح إلى main وحذف الفروع المدموجة فقط، بلا نشر.

## خريطة الاعتماد

المسار الخطي: main → #3 SSH bootstrap → #4 release/inbox preflight → فرع MariaDB contract (54d2907، بلا PR عند الجرد) → #5 departments/roles → #6 users → #8 code sequences → #9 reservation service → #11 first Owner → #12 password policy → #13 replacement → #14 credentials → #15 onboarding → #16 email request/consume.

فرعان جانبيان: #7 inbox consume من #4، و#10 login preview من #8. لا يحمل آخر فرع هوية هذين الفرعين تلقائياً.

## ضوابط العملية

- المصدر المرجعي هو head الحالي لكل PR ومراجعة بطاقته وCI؛ لا تكفي علامة خضراء وحدها أو رقم PR.
- يغلق فرع MariaDB الوسيط بطلب واضح ومراجعة مستقلة قبل دمج #5.
- يستخدم merge commit، بلا squash أو إعادة كتابة تاريخ؛ يتحقق من بقاء الفروع الأصلية أسلافاً للنتيجة.
- لا يدمج فرعاً جانبياً إذا ظهرت تعارضات غير مراجعة. يحل التعارض على نطاق ثابت ثم يراجعه Claude وتجرى فحوص التكامل.
- لا توجد workflow تنشر إلى الاستضافة: ci.yml تفحص وتبني حزمة فقط، وmariadb-contract.yml تعمل على crm_ci_test المعزولة. أي نشر لاحق مهمة مستقلة.
- يحذف remote ref فقط بعد إثبات merged والـancestry وعدم استعماله كقاعدة لطلب مفتوح. تبقى worktrees المحلية وتغييرات المستخدم محفوظة؛ تنظيفها خطوة لاحقة آمنة.
- لا يعطى اكتمال Git معنى اكتمال البريد/TOTP/HTTP أو جاهزية bootstrap؛ FIRST_LOGIN_READY يبقى false.

## الحالة

راجع Claude الخطة قراءة فقط: السلسلة الخطية تعطي نفس شجرة كل head مراجع؛ لا مانع كودي. وافق على 99b5a48..54d2907 (workflow واختبار MariaDB فقط)؛ أنشئ PR #17 وفحوصه الحالية ناجحة. الفرعان الجانبيان يحتاجان حل تعارضات توثيق فقط ومراجعة مستهدفة وCI للتجميع الجديد؛ #7 يزيد fail-on-warning و#10 يحتاج مرجع UI0 مستقل. يتولى Codex إعادة تأكيد remote SHA/ancestry، وتغيير bases إلى main قبل حذف أي remote ref. لا نشر؛ بوابات التشغيل الحي منفصلة.

مرجع مراجعة الفرع الوسيط S-02-DB0: base 99b5a48، review 54d2907، PR #17. اختبر MariaDbContractTest قاعدة crm_ci_test فقط وتفعيل CRM_MARIADB_TEST، ويثبت الانعزال/الترميز/المحرك/معاملة قصيرة؛ CI يرفض skip/warnings. لا حسابات أو DB حية؛ مراجعة Claude ضمن S-02-GIT1 قبل الدمج. تسجل نتائج main النهائية لاحقاً.
