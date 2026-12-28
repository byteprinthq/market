<?php

// The settings on the page Byteprint: ext-market::settings.<key>.label and .help.
return [
    'tab_sources' => '来源',
    'tab_limits' => '限制',
    'modrinth' => [
        'label' => 'Modrinth',
        'help' => '插件、模组、整合包、数据包和资源包。向 api.modrinth.com 查询。',
    ],
    'hangar' => [
        'label' => 'Hangar',
        'help' => 'Paper、Velocity 和 Waterfall 的插件。向 hangar.papermc.io 查询。',
    ],
    'spiget' => [
        'label' => 'SpigotMC',
        'help' => 'SpigotMC 的插件，通过 api.spiget.org 读取。没有校验和；许多只是链接。',
    ],
    'umod' => [
        'label' => 'uMod',
        'help' => 'Rust 的插件。向 umod.org 查询。',
    ],
    'thunderstore' => [
        'label' => 'Thunderstore',
        'help' => 'Valheim 的模组。向 thunderstore.io 查询。没有校验和。',
    ],
    'curseforge_key' => [
        'label' => 'CurseForge 密钥',
        'help' => '填写你自己在 console.curseforge.com 获取的密钥后，CurseForge 才会出现。你需遵守其条款。',
    ],
    'contact' => [
        'label' => '来源如何联系你',
        'help' => '电子邮箱或网站，会随每次查询发送给来源。来源在封禁某人之前希望能联系到对方。留空：不发送任何内容。',
    ],
    'eggs' => [
        'label' => 'Eggs',
        'help' => 'Market 只在使用这些 egg 的服务器上显示。不选择：在所有有内容可提供的服务器上显示。',
    ],
    'limit' => [
        'label' => '每台服务器的最多文件数',
        'help' => '插件、模组和数据包合计。0：不限制。整合包不计入。',
    ],
    'max_mb' => [
        'label' => '最大文件大小（MB）',
        'help' => '更大的文件不会安装，也不会读取来识别。',
    ],
    'keep_days' => [
        'label' => '更改可撤销的天数',
        'help' => '旧文件保存在服务器的 .market 文件夹中，并计入其磁盘空间。',
    ],
    'look' => [
        'label' => '每天查找新版本',
        'help' => '菜单中的小数字显示有多少个新版本。任何内容都不会自动更新。',
    ],
    'blocked' => [
        'label' => '已屏蔽的项目',
        'help' => '项目页面的链接，或其地址中的名称。任何人都无法找到或安装这些项目。',
    ],
    'tags' => [
        'label' => '仅玩家需要的模组列表',
        'help' => '更正部分模组的错误标记，使其不会安装到服务器上。每天向 pyrohost.github.io 查询一次。',
    ],
    'merge' => [
        'label' => '合并资源包',
        'help' => '多个资源包合并为一个文件。玩家的游戏会从本面板下载，因此面板必须能被玩家访问。',
    ],
    'merge_mb' => [
        'label' => '合并后的资源包：最大 MB',
        'help' => '一个服务器的所有资源包合计大小上限。游戏最多接受 250。',
    ],
];
