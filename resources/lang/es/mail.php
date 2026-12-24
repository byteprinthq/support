<?php

return [
    'hello' => 'Hola:',
    'bye' => 'Un saludo,',
    'link' => 'Si el botón no funciona, copia esta dirección en tu navegador:',
    'open' => 'Abrir la solicitud',
    'no_reply' => 'Responde en el panel, por favor. Las respuestas a este correo no se leen.',
    'team' => 'El equipo',
    'answer' => [
        'subject' => 'Nueva respuesta a tu solicitud',
        'subject_title' => 'Respuesta: :title',
        'text' => 'Hay una respuesta de: :who',
    ],
    'solved' => [
        'subject' => 'Tu solicitud se marcó como resuelta',
        'subject_title' => 'Resuelta: :title',
        'text' => 'Tu solicitud «:title» se marcó como resuelta. Si aún falta algo, ábrela de nuevo y escríbenos.',
    ],
    'quiet' => [
        'subject' => 'Tu solicitud se marcó como resuelta',
        'subject_title' => 'Resuelta: :title',
        'text' => 'Hace tiempo que no sabemos de ti sobre «:title», así que la damos por resuelta. Si no lo está, ábrela de nuevo y escríbenos.',
    ],
    'new' => [
        'subject' => 'Nueva solicitud de ayuda',
        'subject_title' => 'Solicitud nueva: :title',
        'text' => ':who pide ayuda. Servidor: :server',
    ],
    'reply' => [
        'subject' => 'Nuevo mensaje en una solicitud',
        'subject_title' => 'Mensaje nuevo: :title',
        'text' => ':who ha escrito. Servidor: :server',
    ],
    'waiting' => [
        'subject' => 'Esperamos tu respuesta',
        'subject_title' => 'Esperando tu respuesta: :title',
        'text' => 'El equipo espera tu respuesta a «:title». Sin ella se dará por resuelta, días restantes: :days.',
    ],
    'late' => [
        'subject' => 'Una solicitud espera demasiado',
        'subject_title' => 'Espera demasiado: :title',
        'text' => ':who sigue esperando respuesta a «:title». Servidor: :server',
    ],
];
