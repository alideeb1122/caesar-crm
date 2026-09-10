# سجل القرارات المعمارية ADR

يُنشأ ملف ADR عندما يكون القرار طويل الأثر أو يصعب تغييره لاحقاً، مثل اختيار التقنية أو طريقة الصلاحيات أو حدود التكامل.

## قالب الاسم

`NNNN-short-decision-name.md`

## محتوى القرار

- الحالة.
- التاريخ.
- السياق.
- القرار.
- الأسباب.
- النتائج والقيود.

## القرارات الحالية

- `0001-greenfield-boundary.md`: حدود المشروع الجديد عن الأنظمة الحالية.
- `0002-portable-deployment-and-data-safety.md`: قابلية نقل الاستضافة وسلامة البيانات.
- `0003-relational-database-platform.md`: مقترح قاعدة علائقية مستقلة ومحرك MySQL/MariaDB حديث.
- `0004-cloudflare-free-edge-protection.md`: اعتماد Cloudflare Free كطبقة DNS وProxy وحماية أولية أمام CRM الداخلي.
