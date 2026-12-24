<?php

return [
    'server' => [
        'support' => [
            'access' => 'Permitió al equipo de soporte ver el servidor, horas: :hours',
            'access-end' => 'El equipo de soporte ya no puede ver el servidor',
            'look' => 'Vio el servidor para el equipo de soporte',
        ],
    ],
    'admin' => [
        'support' => [
            'options' => 'Cambió los ajustes de soporte: :changed',
            'subject' => 'Guardó el tema de soporte :name',
            'subject-delete' => 'Quitó el tema de soporte :name',
            'member' => 'Definió los permisos de :username en el equipo de soporte: :rights',
            'member-delete' => 'Quitó a :username del equipo de soporte',
            'export' => 'Descargó todas las solicitudes de soporte de :username',
            'forget' => 'Eliminó todas las solicitudes de soporte de :username: :count',
            'delete' => 'Eliminó una solicitud de soporte de :username',
            'begin' => 'Añadió el conjunto :name a Soporte',
            'article' => 'Guardó el artículo de ayuda :name',
            'article-delete' => 'Quitó el artículo de ayuda :name',
        ],
    ],
];
