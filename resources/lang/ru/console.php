<?php

declare(strict_types=1);

return [
    'hints' => [
        'update_actor_required' => 'Укажите, кто выполняет: добавьте --actor=<subject_ref действующего администратора>, например --actor=user:admin_identity:1 (число — id администратора). Сайт проверит его право и запишет его в журнал.',
        'update_actor_invalid' => 'Значение --actor — не subject_ref. Укажите subject_ref действующего администратора в виде тип:id, например --actor=user:admin_identity:1 (число — id администратора).',
    ],
];
