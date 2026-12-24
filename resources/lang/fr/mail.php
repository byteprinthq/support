<?php

return [
    'hello' => 'Bonjour,',
    'bye' => 'Cordialement,',
    'link' => 'Si le bouton ne fonctionne pas, copiez cette adresse dans votre navigateur :',
    'open' => 'Ouvrir la demande',
    'no_reply' => 'Merci de répondre dans le panneau. Les réponses à cet e-mail ne sont pas lues.',
    'team' => 'L’équipe',
    'answer' => [
        'subject' => 'Nouvelle réponse à votre demande',
        'subject_title' => 'Réponse : :title',
        'text' => 'Vous avez une réponse de : :who',
    ],
    'solved' => [
        'subject' => 'Votre demande a été marquée comme résolue',
        'subject_title' => 'Résolue : :title',
        'text' => 'Votre demande « :title » a été marquée comme résolue. S’il manque encore quelque chose, rouvrez-la et écrivez-nous.',
    ],
    'quiet' => [
        'subject' => 'Votre demande a été marquée comme résolue',
        'subject_title' => 'Résolue : :title',
        'text' => 'Nous n’avons pas eu de nouvelles de vous au sujet de « :title » depuis un moment et la considérons comme résolue. Sinon, rouvrez-la et écrivez-nous.',
    ],
    'new' => [
        'subject' => 'Nouvelle demande d’aide',
        'subject_title' => 'Nouvelle demande : :title',
        'text' => ':who demande de l’aide. Serveur : :server',
    ],
    'reply' => [
        'subject' => 'Nouveau message dans une demande',
        'subject_title' => 'Nouveau message : :title',
        'text' => ':who a écrit. Serveur : :server',
    ],
    'waiting' => [
        'subject' => 'Nous attendons votre réponse',
        'subject_title' => 'En attente de votre réponse : :title',
        'text' => 'L’équipe attend votre réponse à « :title ». Sans réponse, la demande sera considérée comme résolue, jours restants : :days.',
    ],
    'late' => [
        'subject' => 'Une demande attend trop longtemps',
        'subject_title' => 'Attend trop longtemps : :title',
        'text' => ':who attend toujours une réponse à « :title ». Serveur : :server',
    ],
];
