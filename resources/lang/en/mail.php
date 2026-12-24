<?php

return [
    'hello' => 'Hello,',
    'bye' => 'Best regards,',
    'link' => 'If the button does not work, copy this address into your browser:',
    'open' => 'Open the request',
    'no_reply' => 'Please answer in the panel. Replies to this e-mail are not read.',
    'team' => 'The team',
    'answer' => [
        'subject' => 'New answer to your request',
        'subject_title' => 'Answer: :title',
        'text' => 'There is an answer from: :who',
    ],
    'solved' => [
        'subject' => 'Your request was marked as solved',
        'subject_title' => 'Solved: :title',
        'text' => 'Your request “:title” was marked as solved. If something is still missing, open it again and write to us.',
    ],
    'quiet' => [
        'subject' => 'Your request was marked as solved',
        'subject_title' => 'Solved: :title',
        'text' => 'We have not heard from you about “:title” for some time, so we take it as solved. If it is not, open it again and write to us.',
    ],
    'new' => [
        'subject' => 'New request for help',
        'subject_title' => 'New request: :title',
        'text' => ':who asks for help. Server: :server',
    ],
    'reply' => [
        'subject' => 'New message in a request',
        'subject_title' => 'New message: :title',
        'text' => ':who wrote. Server: :server',
    ],
    'waiting' => [
        'subject' => 'We are waiting for your answer',
        'subject_title' => 'Waiting for you: :title',
        'text' => 'The team is waiting for your answer to “:title”. Without one it counts as solved in :days days.',
    ],
    'late' => [
        'subject' => 'A request waits too long',
        'subject_title' => 'Waits too long: :title',
        'text' => ':who still waits for an answer to “:title”. Server: :server',
    ],
];
