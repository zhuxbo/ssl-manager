<?php

return [
    // CA 名称（小写）映射到委托 CNAME 前缀。
    'ca_map' => [
        'sectigo' => ['prefix' => '_pki-validation'],
        'certum' => ['prefix' => '_certum'],
        'digicert' => ['prefix' => '_dnsauth'],
        'globalsign' => ['prefix' => '_dnsauth'],
        'trustasia' => ['prefix' => '_dnsauth'],
        'sheca' => ['prefix' => '_dnsauth'],
        'cfca' => ['prefix' => '_dnsauth'],
        'wotrus' => ['prefix' => '_dnsauth'],
    ],

    'default' => ['prefix' => '_dnsauth'],
];
