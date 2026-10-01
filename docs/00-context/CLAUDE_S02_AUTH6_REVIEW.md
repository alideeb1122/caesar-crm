# S-02-AUTH6 — إعداد TOTP لأول Owner

الحالة: AUTH6a مقبولة ككود ومراجعة وCI على 302cf7a؛ AUTH6b للخدمة لم تنفذ بعد. Base 9cebd14b5e4aff246479b4b588396c4830e810da، feature/s02-owner-totp، PR #19. Claude يخطط ويراجع، Codex ينفذ ويختبر. لا تغيير أنظمة قديمة أو أسرار أو نشر أو DB حية.

## نتيجة التخطيط واعتماد المالك

إغلاق AUTH6a: أعاد Claude مراجعة التقوية على 302cf7a وأغلق O1/O3 بلا مانع أو تراجع مهم. نجحت CI push 36866001957 وPR 36866008699 وMariaDB push 36866001773 وPR 36866008707. أثبت Codex السجلات: 174 اختباراً/3341 تحققاً بلا skip قبل وبعد full rollback، و16 اختباراً/105 تحققات بعد rollback الجدولين. الملاحظات الاختيارية الأخرى ليست موانع، وAUTH6b تحتاج اختبار الخوارزمية/replay/proof والنسخة المحددة. التراجع التشغيلي يفترض منع كتابات متزامنة وBackup؛ فحص exists ثم DROP ليس قفلاً لكتابة متسابقة. لا تنفيذ حي أو قبول دخول من هذه النتائج. النسخة التوثيقية التالية تحتاج فحوص head قبل الدمج.

الأسطر التالية سجل التخطيط والمراجعة الأولية، لا الحالة الحالية.

مراجعة c410c69: Claude لم يجد مانعاً في المخطط/الاختبارات/offsets. نجحت CI push 36865297382 وMariaDB push 36865297358: 173 اختباراً/3331 تحققاً بلا skip قبل وبعد full rollback و15/95 بعد rollback منعزل. عالج Codex O1 بإضافة رفض down عند أي بيانات في كل جدول، واختبار عدم فقد الصفوف؛ وعالج O3 بإثبات counter=5 مع قفل NULL ورفض UPDATE يكسر تأكيد الخطوة. تحتاج التقوية CI/review مستهدفة. O2 اسم CHECK الدقيق تحسين اختياري؛ O4 تأكيد حفظ نسخة المجموعة يعالج في AUTH6b بواسطة version صريح، O5 rollback الجدولين مثبت في خطوة منفصلة.

AUTH6a جاهزة للمراجعة الأولية على commit يثبته Codex: المخطط فقط، لا خدمة. المحلي lint/Pint/diff-check ناجح و345/154 pass/191 skip/743 assertions؛ 15 اختبار مخطط MariaDB الجديدة لم تنفذ محلياً. راجع الـDDL وTotpSchemaTest وoffsets rollback 2/4/5/6/7/8 بعد إضافة migrationين، وإعادة الإنشاء/full reset، ودقة حدود التوثيق. لا تقبل OTP/replay/المصادقة لأنها غير منفذة. لا كتابة من Claude.

Claude قدم خطة قراءة فقط: خدمة FirstOwnerTotp منفصلة، user → credential → recovery rows، تشفير Laravel، خطوة زمنية محفوظة ضد replay، حد محاولات لا يتراجع عند الخطأ، وإصدار الرموز تحت القفل. أكد فصل إعداد TOTP عن الدخول العادي وHTTP والجلسة الفعالة. اعتمد المالك السياسات في D-229 وD-230؛ صحح Codex اقتراح reissue بحيث يحتاج كلمة مرور جديدة الفحص لا proof قديم وحده، وتأكيد حفظ يحمل set_version لمنع تأكيد مجموعة استبدلت بالتنافس.

التنفيذ مقسم: AUTH6a مخطط الجدولين وقيودهما/rollback فقط؛ AUTH6b خدمة الإعداد والتأكيد وإعادة إصدار الرموز والتنافس؛ كل واحدة تمر على Claude قبل القبول. لا توصف AUTH6a بأنها TOTP يعمل. مرشح مكتبة الخدمة pragmarx/google2fa 9.x، MIT ومتطلبات PHP ^8.0 حسب المصدر الرسمي، API يراجع في النسخة المثبتة لاحقاً؛ لا مكتبة مثبتة في AUTH6a. مصادر الفحص: https://github.com/antonioribeiro/google2fa/blob/9.x/composer.json وsrc/Google2FA.php. اختبارات الخوارزمية ومراجعة تفعيل التشغيل لاحقة لا تعنيها توافقات manifest.

خالف Codex قيد Claude المقترح الذي يمنع used_at وrevoked_at معاً: إبطال مجموعة قد يشمل رمزاً سبق استخدامه مع حفظ التاريخ، فلا يوجد قرار يمنع العلامتين. ولا يدعي DDL فرض العدد عشرة أو منع replay أو تشفير مادة secret_ciphertext؛ هذه مسؤولية الخدمة واختباراتها. AUTH6a تضيف أعمدة enrollment_expires_at وlast_used_timestep وfailed_attempts وlocked_until وrecovery_codes_acknowledged_at وrecovery_set_version للعقد، ولا تنفذ دورتها.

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
