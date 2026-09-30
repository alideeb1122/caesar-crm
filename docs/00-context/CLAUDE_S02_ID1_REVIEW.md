# S-02-ID1 — مرجع مراجعة Claude

- الهدف: جدول `users` واحد على MariaDB 10.11، فوق جدولي `departments` و`roles` من S-02-ID0، تمهيداً للهوية والحجوزات.
- النطاق: migration ذري واحد، قيود الصف الواحد وFK/UNIQUE، واختبار CI للإنشاء والتراجع المنعزل وإعادة الإنشاء. لا seed أو إنشاء حسابات حية، لا login أو صلاحيات أو Staging أو دمج.
- المراجع: D-026 وD-035 وD-180 وD-183 وD-184 وD-224؛ `docs/02-architecture/data-model/01-identity-organization-access.md` و`docs/02-architecture/DATABASE_STRATEGY.md`.
- Git: `feature/s02-users-schema` من `feature/s02-identity-tables@65c2988`. PR ومراجعة النطاق النهائي ينتظران CI.
- تحقق محلي: `php -l` وPint وFoundationTest (4 اختبارات/15 تحققاً) و`git diff --check` نجحت. MariaDB وCI ومراجعة Claude للكود تنتظر التنفيذ.
- حدود القاعدة: لا تفرض هذه الشريحة صلاحية Owner بلا قسم، ولا تضمن نهائية `terminated` أو عدم حذف الصف أو بقاء آخر رئيس؛ تلك سياسات خدمة ومعاملات واختبارات لاحقة. لا تفرض تفرد `previous_user_id` لأن القرار المعتمد يجيز مرجع الحساب السابق دون قصره على خليفة واحد. لا تمسح إلا `password_hash` و`recovery_email` عند `terminated` وفق D-184، وتبقى الجلسات والرموز لخدماتها المستقبلية.
- المطلوب من Claude: مراجعة قراءة فقط للكود وCI مقابل القرارات المعتمدة؛ صنّف مانع/مهم/اختياري، وركز على سلامة MariaDB DDL والقيود تحت collation، صحة اختبارات الرفض، التراجع المنعزل، وما يجب أن يبقى للخدمة. لا تعدل الملفات.

## نتيجة المراجعة ورد Codex

قيد الانتظار.
