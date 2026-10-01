# S-02-AUTH5 — عامل إرسال تحقق البريد الأول

## البطاقة

قيد التخطيط؛ Claude يخطط ويراجع، Codex ينفذ ويختبر. Base a19522b؛ فرع feature/s02-email-delivery. بعد تكامل main تحفظ ancestry دون إعادة كتابة تاريخ. هذه بطاقة البريد فقط؛ TOTP في AUTH6، وHTTP/تفعيل الحساب والنشر مهام منفصلة.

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

اختبارات crm_ci_test فقط: تنافس عاملين، إلغاء/تغيير البريد/الحالة قبل الإرسال، CAS وإعادة الطلب أثناء الإرسال، مهلة الرابط، فشل وإبهام وانقطاع بعد claim/mint، عدم تسريب الأسرار وعدم SMTP داخل transaction. لا حساب حي أو نشر أو تشغيل Cron أو اتصال SMTP خارجي في التخطيط أو الاختبارات. المراجعة التالية على diff ثابت؛ لا ادعاء اكتمال إرسال من queued أو fake.
