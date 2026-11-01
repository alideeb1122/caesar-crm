# مراجعة S12-ATT1b-C — أوامر الدوام والقراءة

الحالة: مرشح بانتظار MariaDB ومراجعة إصلاحات الملخص. الفرعfeature/s12-attendance؛ base f199efda65367e75debbaede549f474f741aebfd المقبول أساساً. النطاق10ملفات جديدة: AttendanceAccess/Clock/Reads/AutoClose، لغتاattendance، AttendanceTestCase واختباراتClock/Access/Reads. Codex يملكCI/docs؛ Claude83d304d3نفذ وحرر، مستقل09c570df راجع قراءةفقط/readOnlyViolation=false. المرجع ATTENDANCE_WORKFLOW_SPEC وD115–D122/D172/D270–D272 وschema65 الفعلي.

العقود: recorder employee/head نشطان وقسمفعال،HR/Ownerقراءفقط،EmployeeبـHRيسجل؛ رأسنطاقالتقريرتاريخيقسم،وسجلشخصيللرئيسبمرشحذاتهفقط. StaffSessions يقفلuserقبلالوقت؛ الخروج يحددid/version/type ويحملقسم/يومبدءالجلسة. ledgerمنفصللكلمستخدم/أمرومفتاح/هاش؛الحركةالأصليةلاتتغيروالحالةالحاليةحقلمنفصل. التدقيقوالحركةوالجلسةوالمحاولةذرية. الإغلاق24hعندالحدبالضبطبلاactorمصطنع،وبقاءclosureرغمرفضخروجمتأخر. لا تغييرمخطط65أوتثبيتمكتباتأونشر.

| الملاحظة | رد Codex | الحالة |
|---|---|---|
| M1 نقصمخمّنللفارغ/المفتوح/بانتظارHR | لاdeficitحتىاكتمالالبياناتواليوم،ولاrequired/remainingلفارغبلاeligibilityمؤرخة | إصلاحواختبارمحلي،DBمعلق |
| M2 تقريرقسمجزئيقديفوتساعاتقسمآخر | requirement_known=false وdeficit/required/remaining=null للجزئي،المددالمرئيةتبقىكماهي | إصلاحواختبارمحلي،DBمعلق |
| S1 الرئيسيفقدسجلهالشخصيبعدالنقل | لا نعتمدORيوسعتقريرالقسم؛مرشحuser_id=الفاعلنفسيقرأالشخصيالكاملفقط | regression،DBمعلق |
| S2 حد24h | قبلالحدبثانيةوعندالحد،وفشلauditautoذري | regression،DBمعلق |

التحقق المحلي85اختباراً:26ناجحاً/47assertions/59DBskips؛Pintوgitdiffcheckناجحان. الاختباراتالجديدة24حالةDBبمافيهاعمليتاPHPحقيقيتانتتنافسانعلىقفلuser،لاmockللـDB. لا نتيجةDBمنالتخطي؛قَبولبعدCIالأولي/الرجوع65/الإعادةالكاملةمعكلالقديم. لاواجهةأوعاملدوريأوإشعاراتأوتسوياتHRأوreports/exports. تمديدHRلاحقاًيحفظoriginalendpointsحتىلايكسرreplay.
