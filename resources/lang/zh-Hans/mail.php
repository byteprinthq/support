<?php

return [
    'hello' => '您好，',
    'bye' => '此致',
    'link' => '如果按钮无效，请将此地址复制到浏览器中：',
    'open' => '打开请求',
    'no_reply' => '请在面板中回复，对本邮件的回复不会被查看。',
    'team' => '团队',
    'answer' => [
        'subject' => '您的请求有新回复',
        'subject_title' => '回复：:title',
        'text' => '您收到来自 :who 的回复',
    ],
    'solved' => [
        'subject' => '您的请求已标记为已解决',
        'subject_title' => '已解决：:title',
        'text' => '您的请求“:title”已标记为解决。如仍有问题，请重新打开并留言。',
    ],
    'quiet' => [
        'subject' => '您的请求已标记为已解决',
        'subject_title' => '已解决：:title',
        'text' => '关于“:title”，我们已有一段时间未收到您的回复，因此视为已解决。如尚未解决，请重新打开并留言。',
    ],
    'new' => [
        'subject' => '新的帮助请求',
        'subject_title' => '新请求：:title',
        'text' => ':who 请求帮助。服务器：:server',
    ],
    'reply' => [
        'subject' => '请求中有新消息',
        'subject_title' => '新消息：:title',
        'text' => ':who 发来消息。服务器：:server',
    ],
    'waiting' => [
        'subject' => '我们正在等待您的回复',
        'subject_title' => '等待您的回复：:title',
        'text' => '团队正在等待您对“:title”的回复。如不回复，:days 天后将视为已解决。',
    ],
    'late' => [
        'subject' => '有请求等待过久',
        'subject_title' => '等待过久：:title',
        'text' => ':who 仍在等待对“:title”的回复。服务器：:server',
    ],
];
