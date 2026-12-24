<?php

return [
    'server' => [
        'support' => [
            'access' => '允许支持团队查看服务器，小时数：:hours',
            'access-end' => '支持团队已无法查看服务器',
            'look' => '以支持团队身份查看了服务器',
        ],
    ],
    'admin' => [
        'support' => [
            'options' => '更改了支持设置：:changed',
            'subject' => '保存了支持主题 :name',
            'subject-delete' => '移除了支持主题 :name',
            'member' => '设置了 :username 在支持团队中的权限：:rights',
            'member-delete' => '将 :username 移出支持团队',
            'export' => '下载了 :username 的所有支持请求',
            'forget' => '删除了 :username 的所有支持请求：:count',
            'delete' => '删除了 :username 的一个支持请求',
            'begin' => '向支持添加了预设 :name',
            'article' => '保存了帮助文章 :name',
            'article-delete' => '移除了帮助文章 :name',
        ],
    ],
];
