<?php

return [
    'server' => [
        'support' => [
            'access' => 'A permis à l’équipe d’assistance de consulter le serveur, heures : :hours',
            'access-end' => 'L’équipe d’assistance ne peut plus consulter le serveur',
            'look' => 'A consulté le serveur pour l’équipe d’assistance',
        ],
    ],
    'admin' => [
        'support' => [
            'options' => 'A modifié les réglages d’assistance : :changed',
            'subject' => 'A enregistré le sujet d’assistance :name',
            'subject-delete' => 'A retiré le sujet d’assistance :name',
            'member' => 'A défini les droits de :username dans l’équipe d’assistance : :rights',
            'member-delete' => 'A retiré :username de l’équipe d’assistance',
            'export' => 'A téléchargé toutes les demandes d’assistance de :username',
            'forget' => 'A supprimé toutes les demandes d’assistance de :username : :count',
            'delete' => 'A supprimé une demande d’assistance de :username',
            'begin' => 'A ajouté l’ensemble :name à l’assistance',
            'article' => 'A enregistré l’article d’aide :name',
            'article-delete' => 'A retiré l’article d’aide :name',
        ],
    ],
];
