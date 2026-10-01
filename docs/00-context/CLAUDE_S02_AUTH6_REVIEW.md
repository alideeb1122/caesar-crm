# S-02-AUTH6 — إعداد TOTP لأول Owner

الحالة: تخطيط فقط. Base 9cebd14b5e4aff246479b4b588396c4830e810da، feature/s02-owner-totp. Claude يخطط ويراجع، Codex ينفذ ويختبر. لا تغيير أنظمة قديمة أو أسرار أو نشر أو DB حية.

## مصادر محددة

- TASK_BOARD.md نطاق البطاقة؛ AGENTS.md وCOLLABORATION.md الأدوار والحدود.
- DECISIONS.md: D-064 وD-129 وD-171 وD-176 وD-182 وD-184 وD-226.
- data-model/01-identity-organization-access.md: user_totp_credentials وrecovery_codes.
- app/Identity/FirstOwnerOnboarding.php وFirstOwnerCredentials.php وFirstOwnerEmailVerification.php، واختبارات AUTH3/AUTH4 لإعادة استخدام proof والأقفال لا نسخ قواعد الأهلية.

## المطلوب في التخطيط

أبسط شريحة backend لإعداد TOTP لأول Owner بعد تغيير الكلمة وتوثيق البريد، مع إثبات server-side onboarding محدود بنفس المهلة. اقترح مكتبة MIT صغيرة مدعومة ومتوافقة مع PHP 8.4؛ لا تنفذ تشفير/خوارزمية OTP يدوياً ولا تثبت حزمة. افصل إعداد السر غير المؤكد عن تأكيد OTP وإصدار عشرة رموز استرداد عشوائية أحادية العرض ومجزأة. لا تعرض سر credential مؤكد مجدداً ولا تجعل فقد الرد يتيح تدوير credentials بصمت.

حدد API وترتيب الأقفال ومخطط الجداول وحقول منع replay والحدود والتنافس. حدد ما يحتاج قرار المالك: drift، قفل المحاولات، مهلة الإعداد/إعادة طلبه، أثر فقد الرد عند عرض رموز الاسترداد. لا تورث حدود كلمة المرور تلقائياً كتغيير سياسة TOTP ولا تعتبر التفعيل/جلسة الأقسام ضمن البطاقة. لا HTTP/QR CDN أو خدمة خارجية أو emergency/reset. طبقات HTTP وactive/session لاحقة بعد المراجعة.

تحقق خصوصاً من pendingOwner(): يجب بناء query خارج transaction؛ إعادة assertProof تحت قفل user وبعد الانتظار. bootstrap المكتمل شرط أهلية، وليس سبب رفض. لا تخزن secret أو recovery raw في جلسة المتصفح/DB plaintext/السجلات؛ السر مشفر بمفتاح التطبيق، والرموز نصها يظهر مرة واحدة فقط. اقترح إثبات MariaDB 10.11 للقيود/rollback والتنافس الفعلي، RFC vectors/clock/replay/expiry، وفشل التشفير وإلغاء الحساب/البريد وتغير proof. لا تختبر بفك أمان الخدمة أو mock يحجب المسار الحقيقي.

قدم خطة ومخاطر وأسئلة قصيرة فقط، بلا كتابة كود أو تغييرات أو commits أو push. البدء لا يعني اكتمال الدخول أو وجود حساب Owner حي.
