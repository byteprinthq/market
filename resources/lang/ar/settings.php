<?php

// The settings on the page Byteprint: ext-market::settings.<key>.label and .help.
return [
    'tab_sources' => 'المصادر',
    'tab_limits' => 'الحدود',
    'modrinth' => [
        'label' => 'Modrinth',
        'help' => 'إضافات ومودات وحزم مودات وحزم بيانات وحزم موارد. يسأل api.modrinth.com.',
    ],
    'hangar' => [
        'label' => 'Hangar',
        'help' => 'إضافات لـ Paper وVelocity وWaterfall. يسأل hangar.papermc.io.',
    ],
    'spiget' => [
        'label' => 'SpigotMC',
        'help' => 'إضافات SpigotMC، تُقرأ عبر api.spiget.org. دون مجاميع تحقق، وكثير منها روابط فقط.',
    ],
    'umod' => [
        'label' => 'uMod',
        'help' => 'إضافات للعبة Rust. يسأل umod.org.',
    ],
    'thunderstore' => [
        'label' => 'Thunderstore',
        'help' => 'مودات للعبة Valheim. يسأل thunderstore.io. دون مجاميع تحقق.',
    ],
    'curseforge_key' => [
        'label' => 'مفتاح CurseForge',
        'help' => 'يظهر CurseForge بعد أن تُدخل مفتاحًا خاصًا بك من console.curseforge.com. تسري عليك شروطهم.',
    ],
    'contact' => [
        'label' => 'كيف يمكن للمصادر التواصل معك',
        'help' => 'عنوان بريد إلكتروني أو موقع يُرسل مع كل سؤال إلى المصادر. تفضّل المصادر وجوده قبل أن تحظر أحدًا. فارغ: لا يُرسل شيء.',
    ],
    'eggs' => [
        'label' => 'أنواع الخوادم (Eggs)',
        'help' => 'يظهر المتجر فقط في الخوادم من هذه الأنواع. دون اختيار: في كل خادم يعرف له شيئًا.',
    ],
    'limit' => [
        'label' => 'أكبر عدد من الملفات في الخادم الواحد',
        'help' => 'الإضافات والمودات وحزم البيانات معًا. 0: دون حد. لا تُحسب حزم المودات.',
    ],
    'max_mb' => [
        'label' => 'أكبر حجم للملف بالميغابايت',
        'help' => 'الملفات الأكبر لا تُثبَّت ولا تُقرأ للتعرّف عليها.',
    ],
    'keep_days' => [
        'label' => 'عدد الأيام التي يمكن فيها التراجع عن تغيير',
        'help' => 'تنتظر الملفات القديمة في المجلد .market في الخادم، وتُحسب من مساحته.',
    ],
    'blocked' => [
        'label' => 'المشاريع المحظورة',
        'help' => 'رابط صفحة المشروع، أو اسمه في العنوان. لا يستطيع أحد العثور على هذه المشاريع أو تثبيتها.',
    ],
];
