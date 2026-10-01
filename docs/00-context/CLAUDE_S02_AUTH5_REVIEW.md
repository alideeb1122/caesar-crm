# S-02-AUTH5 — عامل إرسال تحقق البريد الأول

## البطاقة

الحالة الحالية: مقبولة ككود ومراجعة وCI على 88b28d9؛ أغلقت إعادة مراجعة Claude 73059dc..88b28d9 I-1/I-2 بلا مانع جديد، وأغلق Codex شرط I-3: CI push 36847885169 وPR 36847891898 وMariaDB push 36847885125 وPR 36847891915 ناجحة. MariaDB 158/3236 بلا تخطٍ قبل وبعد full rollback، و49/523 بعد rollback الجدولين. محلياً 330/154 ناجحة/176 متخطاة/743 تحققاً؛ Pint/lint/diff-check ناجحة. هذه قبول عامل مقفل لا إرسال حي أو HTTP/TOTP أو نشر. أي head توثيقي لاحق يحتاج CI جديدة قبل الدمج.

نطاق مراجعة التنفيذ: base 9a3d0b2 إلى commit الكود الذي يحدده تسليم Codex. الملفات: FirstOwnerEmailDelivery، helper في FirstOwnerEmailVerification، DeliverFirstOwnerEmail، config/mail.php، ترجمة الرسالة، EmailDeliveryCommandTest وFirstOwnerEmailDeliveryTest، workflow MariaDB وملفات الحالة/القرار/التحقق/المهام/التغيير. لا migrations أو HTTP أو scheduler. المسار المقترح fragment لا يستهلكه GET؛ واجهة HTTP لا تزال مطلوبة قبل فتح الثابت. لا إرسال حي في هذه البطاقة.

نطاق الكود الأول 9a3d0b2..73059dc وPR #18 مسودة؛ CI push/PR وMariaDB push/PR ناجحة (VERIFICATION لأرقام التشغيل). 154 اختباراً/3200 تحققاً بلا تخطٍ قبل وبعد full rollback، و45/487 بعد rollback الجدولين. أضاف Codex تقوية محددة بعد commit لتغيير البريد أو الحالة أو الإلغاء على TransactionCommitted بعد claim وقبل preflight الأخير؛ لا تغيير إنتاجي. يلزم مراجعة التقوية مع head النهائي وCI جديدة؛ لا قبول كامل أو فتح قفل من هذه النتائج الأولية.

## رد مراجعة الكود الأول

Claude راجع 9a3d0b2..73059dc بلا مانع إنتاجي. I-1: أصلح Codex تناقض PROJECT_STATE بين التخطيط ووجود العامل. I-2: ثبتت تقوية الاختبار في a4d9b45، لا dirty tree؛ نقل hook إلى TransactionCommitted وإضافة email/status، تحتاج إعادة تأكيد مستهدفة. I-3: CI/MariaDB الأولى خضراء كما أعلاه، ويلزم head النهائي.

O1: مهلة SMTP لكل socket operation لا للإرسال كله؛ سجل التصحيح ولا وعد بسقف كلي، unknown/CAS يمنعان resend حتى لو طال SMTP. O2: challenge قد يبقى غير ملغى عند رفض recheck؛ لا إرسال أو كشف token، request الجديدة تلغيه وفق D-227؛ تحسين اتساق مؤجل لا تجاوز consume. O3: أحداث ذات مراجع يتيمة نتيجة فساد/تدخل خارج التطبيق قد تعيق batch؛ لا حذف challenge في مسار التطبيق الحالي، ويجب إثبات معالجة dead-letter قبل فتح إرسال حي. O4: يقوي Codex null/mismatched timeout وغياب عمليات DB/Mail للأمر المقفل؛ بقية fault injection تثبت قبل تفعيل حي عند الحاجة. O5: توثق MAIL_TIMEOUT في المثال؛ هوية المرسل/TLS/provider وعمر queued وخطة تفعيل SMTP تراجع في بطاقة التشغيل، لا أسرار مفترضة أو نجاح inbox. O6: scope مصحح إلى class Command واختبارها. لا تنفذ تحسيناً معمارياً غير مطلوب في هذه البطاقة.

بدأت البطاقة بتخطيط Claude وتنفيذ/اختبار Codex، وأغلقت مراجعتها كما أعلاه. Base بدء التخطيط a19522b؛ base مراجعة الكود 9a3d0b2؛ فرع feature/s02-email-delivery. هذه بطاقة البريد فقط؛ TOTP في AUTH6، وHTTP/تفعيل الحساب والنشر مهام منفصلة. سجل الأسئلة والخطة الأولية أدناه تاريخي لا يغير الحالة الحالية.

## مصادر القرار

- D-027: نية الإرسال Outbox، معاملة قصيرة، SMTP خارجها.
- D-227: صلاحية الرابط 900 ثانية من الإرسال؛ أحادي الاستخدام؛ الجديد يبطل السابق؛ cooldown 60 ثانية وخمسة طلبات بالساعة دون تمديد onboarding.
- D-171/D-176/D-226: بريد Owner قبل التفعيل، بلا قسم أو تجاوز أول دخول، proof محدود محفوظ.
- CLAUDE_S02_AUTH4_REVIEW.md وشروط العامل وموانع تسريب query token/referrer.
- data-model/01-identity-organization-access.md: recovery_email_changes؛ 05-shared-services.md: outbox/unknown.

## الأساس المنفذ

FirstOwnerEmailVerification::request يسجل challenge + queued event ذريين؛ consume يتحقق من hash/expiry وأهلية Owner تحت قفل المستخدم ثم التحدي. لا token خام في DB أو outbox، ولا SMTP/worker أو HTTP. config/mail.php الافتراضي log وSMTP timeout فارغ؛ يجب ألا يعتبر log/array أو fallback إلى log تسليماً. BootstrapFirstOwner يبقى FIRST_LOGIN_READY=false.

## التخطيط المطلوب من Claude

حدد أبسط عامل Laravel محدود لنوع identity.recovery_email_verification، وAPI والمسارات واختبارات MariaDB والتنافس والانقطاع. لا تبن منصة عامة أو تنفذ كوداً. عالج ترتيب user → challenge → outbox، claim/lease وCAS للحالات، تحقق الأهلية قبل mint/send، وانتهاء claim أثناء SMTP وعدم تكرار إرسال مقبول أو مجهول. لا تعيد إنشاء رمز الطلب القديم أو تخزنه خاماً؛ بين أثر تعطل العامل بعد mint وقبل/بعد قبول SMTP وكيف يطلب المستخدم رابطاً جديداً ضمن D-227.

كيف تثبت 15 دقيقة من الإرسال دون تمديد رمز قد استهلكه المستخدم بسرعة؟ لا تعد query/timewall تقريبياً سياسة معتمدة جديدة دون بيان. فصل قبول SMTP عن وصول inbox، وسياسة فشل مؤكد مقابل unknown دون نقل 0/2/10 المالية إلى الهوية تلقائياً. حافظ على خطأ آمن بلا نص exception يحوي سر/عنوان/رابط، وروابط من origin ثابت لا مدخل مستخدم.

لا HTTP receiver جاهز: وضح هل تنجز البطاقة العامل باختبار transport محلي مع منع إرسال حي حتى اكتمال receiver، أم يلزم توسيع مسجل لبطاقة HTTP أولاً. لا تفترض SMTP credentials أو provider، ولا تستخدم Mail::fake كدليل إرسال حقيقي. لا تقرأ .env أو مفاتيح. اكشف أي قرار جوهري غير معتمد بسؤال واضح قبل التنفيذ. قدم نظرة اعتماد مختصرة لـAUTH6 بعد البريد، ولا تختر حزمة أو سياسة TOTP بصمت.

## القبول وحدود الأثر

## خلاصة التخطيط وفحص Codex — ليست موافقة تنفيذ

Claude يقترح عاملاً محدوداً بلا migrations جديدة، claim + mint ذريين وSMTP خارج المعاملة، attempt_count كسياج finalize، وتحويل processing المنقطع إلى unknown بلا إعادة عمياء. الرمز الخام في الذاكرة فقط؛ completed يعني قبول SMTP لا وصول inbox. الفحص الحقيقي مع MariaDB وtransport مسجل داخل الاختبار، بلا Mail::fake أو إرسال خارجي. المسار المقترح command في routes/console.php دون scheduler؛ لا حاجة Mailable/template لهذه الرسالة القصيرة. أي تغيير نطاق يسجل قبل التنفيذ.

سؤال المالك Q-1 مفتوح: هل يبدأ 900 ثانية مع mint قبل SMTP، أم من قبول SMTP مع CAS يحمي verified/cancelled؟ طلب Codex الاختيار؛ D-227 لم يغير بعد. Q-2: لا HTTP receiver جاهز، لذا لا إرسال حي بهذه البطاقة ولا فتح gate لمجرد وجود اسم route دون مراجعة حماية receiver.

أغلق المالك Q-1 باعتماد D-228: 900 ثانية من بدء الإرسال. السؤال السابق سجل تاريخ التخطيط؛ لا تمديد expiry بعد SMTP. لا إرسال حي قبل HTTP المراجع.

اعترض Codex على نقطتين تقنيتين قبل التنفيذ: pendingOwner() يرفض surrounding transaction، فيبنى query خارجها أو تعاد أهلية محدودة بطريقة مراجعة؛ لا يستدعى داخله. owner_bootstrap يغلق بعد إنشاء Owner، وهذا شرط onboarding الصحيح لا سبب إلغاء؛ يجب مطابقة owner_user_id/completed_at والدور/status وفق eligibleOwner لا رفض «bootstrap closed». كذلك لا تكفي مهلة lease لحماية حساب تغير بعد claim: يلزم recheck مراجع قبل handoff، مع توثيق نافذة الإلغاء أثناء SMTP ورفض consume للقديم.

AUTH6 تعتمد D-064 وD-129 وD-182؛ عشرة رموز وضرورة تشفير السر معتمدان أصلاً وليسا سؤال قرار جديد. اختيار مكتبة وتفاصيل drift/replay/lockout يأتيان في بطاقة تخطيطها؛ لا تنفيذ TOTP الآن.

أغلقت مراجعة Claude المستهدفة C1/C2/C3/C4: query يبنى خارج transaction؛ bootstrap المكتمل شرط الأهلية؛ recheck قبل SMTP؛ ثابت false يمنع الأمر الحي حتى HTTP مراجع. ثبّت Codex الفصل في FirstOwnerEmailDelivery مع helper bool مشترك للأهلية بدلاً من تكديس claim/send داخل خدمة request/consume. لا migrations جديدة. D-228 تغلق C5؛ يستعمل العامل 900 ثانية من mint/بدء الإرسال ولا يمددها بعد قبول SMTP. المسارات المثبتة في TASK_BOARD، والمراجعة النهائية تراجع هذا الفصل والاختبارات قبل القبول.

اختبارات crm_ci_test فقط: تنافس عاملين، إلغاء/تغيير البريد/الحالة قبل الإرسال، CAS وإعادة الطلب أثناء الإرسال، مهلة الرابط، فشل وإبهام وانقطاع بعد claim/mint، عدم تسريب الأسرار وعدم SMTP داخل transaction. لا حساب حي أو نشر أو تشغيل Cron أو اتصال SMTP خارجي في التخطيط أو الاختبارات. المراجعة التالية على diff ثابت؛ لا ادعاء اكتمال إرسال من queued أو fake.
