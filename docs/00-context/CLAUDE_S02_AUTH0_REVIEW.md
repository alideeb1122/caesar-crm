# S-02-AUTH0 — سياسة الكلمة الجديدة قبل أول الدخول

- Base: `feature/s02-first-owner@01af1ab`، branch `feature/s02-password-policy`.
- المصدر D-036: كلمة دائمة 15 حرفاً على الأقل، دعم العربي والمسافات بلا تركيب مصطنع، منع الشائع/المسرب، تجزئة Laravel آمنة. D-064 وD-176 يبقيان تهيئة Owner مقفلة حتى بقية الدخول والبريد وTOTP.
- النطاق: سياسة تحقق واحدة للكلمة الدائمة واختيار Argon2id عبر Laravel، اختبارات حقيقية للتجزئة/Unicode وبحدود HTTP محاكية فقط، config/hashing.php وapp/Identity وtests وملفات المرجع/الحالة/التحقق/التغيير. لا HTTP login أو جلسة أو كلمة مرور فعلية أو استدعاء بكلمات مستخدمين.

## خطة لمراجعة Claude

1. Argon2id متاح فعلياً في PHP المحلي؛ استخدم config Laravel المقروء من النسخة المثبتة، لا truncate أو trim للكلمة، وأثبت تمييز كلمات UTF-8 المختلفة بعد byte 72. Hash الحالي الافتراضي bcrypt لا يناسب الكلمات العربية الطويلة. احفظ الـdefaults الإنتاجية واختبر بإعدادات اختبار أخف فقط.
2. حد أدنى 15 Unicode character، حد تقني أعلى لحماية الفحص من حمولات عملاقة (مقترح 1024 bytes)، لا فرض uppercase/digit/symbol. رفض المدخل غير UTF-8/الفارغ أو whitespace فقط؛ الرسائل آمنة عربية/إنكليزية. لا تحتاج هذه السياسة استعلام DB.
3. فحص known breaches بطريقة range SHA-1 خمسة أحرف فقط مع Add-Padding كما في Laravel؛ لا نقل كلمة أو hash كامل. timeout محدود، ولا logs للأسرار. لا حساب مستخدم أو مفتاح API.
4. راجعت `Illuminate/Validation/NotPwnedVerifier.php`: failure HTTP/timeout يحول إلى body فارغ ويقبل الكلمة؛ نحتاج fail-closed مع خطأ «تعذر فحص الأمان، حاول لاحقاً» مستقل عن رفض كلمة مسربة. الرد malformed/empty لا يعد نجاحاً، والpadding count=0 لا يعد تسريباً.
5. لا شبكة في tests، fake فقط لحد HTTP، مع إثبات prefix-only/no plaintext، 15 vs14 وUnicode والمسافات، hash long password fidelity، known/nonknown/zero padding وtimeout/non200/malformed. لا تفعيل أول Owner حتى اكتمال بطاقات auth التالية.

المطلوب خطة صغيرة وتصحيح تقني؛ وضّح هل توجد حاجة اعتماد خصوصية مستقل لهذه الآلية الموجودة أصلاً في Laravel، وكيف نغطي «الشائعة» دون قائمة مرتجلة أو تبعية غير مراجعة. لا تنفيذ/تعديل/remote أو تشغيل كلمات مستخدمين. لا توسعة صامتة للتدفق الكامل.

## مراجعة الخطة

وافق Claude على Argon2id واختبارات byte fidelity وعلى rule واحدة محلية مع HTTP محدود عند اعتماده، دون subclass أو binding يغير NotPwnedVerifier العام. اعتماد طرف ثالث وfail-closed ينتظر جواب صاحب المشروع عبر سؤال مستقل؛ لا إرسال أسرار فعلية أو استدعاء خدمة بهوية مستخدم. بدأ الجزء المستقل فقط: config/hashing.php بdriver ثابت وdefaults Laravel للإنتاج، وكلفة أخف داخل tests فقط، بلا إنشاء حساب حي أو فتح bootstrap. فحص دعم Argon2id وكلفة الخادم وبصمات قديمة شرط تفعيل لاحق، لا إثبات Staging.

وافق صاحب المشروع صراحةً على الفحص الخارجي والمنع عند تعذره؛ سُجل D-225 قبل اعتماد الحزمة النهائية. امتدت المسارات إلى lang/ar وlang/en لرسائل فعلية مترجمة وDECISIONS لمصدر القرار. التنفيذ يستخدم ValidationRule ضيقة؛ لا subclass/binding عام، no redirects، timeout 5s/connect 2s، لا retries ولا تسجيل استثناء الاتصال/prefix. لا فحص أثناء الكتابة أو عند تحقق كلمة قائمة؛ هذه قاعدة لتعيين الكلمة الدائمة لاحقاً فقط، وليست تدفق دخول أو استبدال للكلمة المؤقتة.

مصدر البروتوكول: [توثيق Pwned Passwords الرسمي](https://haveibeenpwned.com/API/v3#PwnedPasswords)، فحص 2026-09-30: prefix خمس خانات، suffix 35 hex وcount، padding count=0، وعدم فحص الأحرف تدريجياً. SHA-1 هنا لحساب range فقط وليس تجزئة تخزين؛ التخزين Argon2id عبر Laravel.

راجع Claude النطاق الثابت `01af1ab..f7317d6` قراءة فقط واعتمده لـCI بلا ملاحظات مانعة أو مهمة. قُوي N1 الاختياري باختبار Location فعلي وخيار allow_redirects=false عند حد HTTP. توضيح N3: تغطية «الشائعة» في D-036 من الكلمات المعروفة ضمن corpus HIBP، لا ضمان اكتشاف كل كلمة ضعيفة أو قائمة مرتجلة جديدة. N4 يبقي فحص أي بصمات bcrypt قديمة بوابة Staging قبل التفعيل؛ لا تحويل بيانات قائم أو تخفيف verify.
