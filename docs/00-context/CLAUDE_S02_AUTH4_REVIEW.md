# S-02-AUTH4 — تحقق بريد أول Owner

Base `ec69496`، فرع `feature/s02-owner-email`. Claude يخطط ويراجع، Codex ينفذ.

## الهدف والحدود

استكمال اعتماد بريد الأونر قبل TOTP والدخول الفعلي. مصادر: D-171 وD-176 وD-129 وD-226 وD-027، `data-model/01-identity-organization-access.md` قسم recovery_email_changes، وخدمات AUTH1/2/3 ومرجع AUTH3 لبوابات CAS وتجديد stamp دون تمديد المهلة.

لا HTTP أو واجهة أو Auth login أو حساب active أو إرسال حقيقي أو فتح bootstrap أو نشر/دمج. لا تخفيف ضوابط البريد أو إضافة تسجيل عام. الاختبارات تستخدم crm_ci_test المعزولة فقط.

## طلب التخطيط

حدد أبسط بطاقة تنفيذ ذات معنى للتحقق الأول من البريد على الأساس الحالي. لا يوجد جدول token أو outbox أو mail dispatcher حالياً؛ لا تبنِ منصة عامة ولا تتجاوز D-027 بإرسال وهمي/متزامن داخل transaction. ميز المتطلبات المعتمدة من سياسة جديدة (عمر رابط تحقق البريد الأول وحدود الإصدار/الفشل). هل تكفي بطاقة challenge persistence/consume بلا إرسال، أم يلزم قرار مالك أو جدول تمهيدي؟ اقترح النطاق والـAPI والقيود والاختبارات والاعتماديات. لا تعدل ملفات ولا تنفذ حسابات/commands/deployment. إذا غاب قرار مهم اذكر سؤالاً واحداً واضحاً قبل التنفيذ.

## الوضع

قيد التنفيذ والفحص المحلي بعد موافقة المالك على D-227. يوجد كود request/consume وmigrations؛ لا إرسال بريد فعلي أو worker أو HTTP.

## تثبيت النطاق بعد موافقة المالك

اعتمد D-227 صراحةً. هذه البطاقة request/consume ومخطط challenge/outbox، بلا worker/mint أو HTTP أو إرسال فعلي؛ لا يعد إنشاء حدث queued وصول بريد. مدة 900 ثانية من الإرسال تنفذ في بطاقة العامل، وحدود طلب الإعادة تنفذ هنا. هذا فصل تنفيذ للبطاقات لا تغيير للنطاق النهائي.

تبسيط الربط المقترح: FirstOwnerEmailVerification يأخذ Laravel Session ويتعاون مع FirstOwnerOnboarding. تعاد قراءة pendingOwner بصف مقفول داخل معاملة قصيرة، ثم assertProof(session, lockedOwner) تتحقق من deadline وstamp دون query أو تخفيف منع المعاملة الخارجية في AUTH3. request وconsume يعيدان هذا التحقق بعد انتظار القفل وقبل الكتابة. بعد consume يجدد AUTH3 الهوية وstamp بنفس الموعد إذا تغير verified_at وحده؛ التغير الآخر يرفض مع بقاء الحفظ الصحيح.

المسارات المسموحة: migrations 000007 outbox و000008 recovery_email_changes، FirstOwnerEmailVerification وFirstOwnerOnboarding، lang/ar/en/email_verification.php، tests/Feature/FirstOwnerEmailVerificationTest.php، mariadb-contract.yml، DECISIONS وDATA_MODEL وdata-model/01 و05 ومرجع AUTH4 والحالة/المهام/التحقق/التغيير. لا إرسال أو تشغيل حي أو جداول نطاق أخرى.

## خلاصة تخطيط Claude وفحص Codex

- يقترح Claude إعادة استخدام `recovery_email_changes` للتحقق الأول (old_email فارغ)، وتسجيل تحدٍ مع `outbox_events` في معاملة واحدة. لا token خام أو بريد في payload_ref؛ يولد worker الرمز عند الإرسال ويحفظ بصمته وموعد انتهاءه، فلا يزعم الطلب وحده إرسال بريد.
- request/consume لا يغيران الحساب إلى active؛ تغيير temporary password شرط سابق، وconsume يحتاج جلسة onboarding صالحة وتحققاً ذرياً من أهلية الحساب وبريده والرمز. النجاح يجدد proof بنفس الموعد؛ لا تمديد للمهلة أو تغيير بريد قائم في هذه البطاقة.
- لاحظ Codex أن guard قبل بدء transaction لا يكفي إذا انتظر قفل الصف حتى انتهت الجلسة: يجب التحقق من الموعد وحالة الأمان بعد الحصول على القفل وقبل الكتابة، دون استدعاء ownerId الحالي الذي يرفض surrounding transaction. يحدد ربط داخلي بسيط ويعيد Claude مراجعته قبل التنفيذ؛ لا تغيير صامت لحد AUTH3.
- الاقتراح السابق أصبح معتمداً صراحةً في D-227: 15 دقيقة من الإرسال، مرة واحدة، الجديد يبطل القديم؛ طلب إعادة بعد 60 ثانية وبحد خمسة خلال ساعة لكل حساب. الطلب المحفوظ ليس إرسالاً؛ mint/send بطاقة لاحقة.
- وافق Claude على الخطة المحددة بشرط: حالة outbox `unknown` لنتيجة SMTP المبهمة؛ اشتراط تغيير كلمة المرور وبريد غير متحقق على صف Owner المقفول؛ وقيود اقتران hash/expiry والتحدي النشط الوحيد والتحقق غير الملغى. تنفذ الشروط في هذه البطاقة وتثبت مراجعتها على commit ثابت.
- يلزم فحص MariaDB والتزامن وrollback قبل القبول؛ تبقى HTTP/TOTP/الدخول الفعلي والنشر بوابات مستقلة.
