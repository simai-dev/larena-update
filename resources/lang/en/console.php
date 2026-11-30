<?php

declare(strict_types=1);

return [
    'hints' => [
        'update_actor_required' => 'Name who acts: add --actor=<subject_ref of an active administrator>, for example --actor=user:admin_identity:1 (the number is the administrator\'s id). The site checks that administrator\'s right and writes the name to the journal.',
        'update_actor_invalid' => 'The --actor value is not a subject_ref. Give one of an active administrator in the form type:id, for example --actor=user:admin_identity:1 (the number is the administrator\'s id).',
    ],
];
