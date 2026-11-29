<?php

declare(strict_types=1);

// larena:solution:check, :install, :rollback (§14 stage 4): the words of the plan and of the refusals; reason codes are in integrity.php.
return [
    'planned' => 'The solution :solution :version can be installed on this site:',
    'refused' => 'The solution cannot be installed on this site; nothing was changed:',
    'present' => 'already installed',
    'install' => 'will be installed',
    'sitepack' => 'content: :ref',
    'settings' => 'settings: :keys',
    'rights_missing' => 'The solution needs addons this site does not have:',
    'try' => 'Try free for :days day|Try free for :days days',
    'buy' => 'Buy',
    'site_not_empty' => 'The site is not empty, a solution is installed only on a clean site. In the way:',
    'records' => ':count own record|:count own records',
    'install_with' => 'Install it with: php artisan larena:solution:install <folder> --apply --actor=<your subject_ref>',
    'installed' => 'The solution :solution :version is installed.',
    'not_installed' => 'The solution :solution :version was not installed:',
    'failed_step' => 'Step «:step»: :reason',
    'rollback_plan' => 'Taking the solution :solution :version back returns the site to the copy made before its install: the code (:from → :to), the database and the files.',
    'rollback_loses' => 'Records made after the install will be lost.',
    // :id, not :solution: Laravel would replace it inside the command name larena:solution:rollback too.
    'rollback_with' => 'Take it back with: php artisan larena:solution:rollback :id --apply --actor=<your subject_ref>',
    'rollback_refused' => 'The solution :solution cannot be taken back:',
    'rolled_back' => 'The solution :solution :version is taken back: the site is as it was before the install.',
    'rollback_failed' => 'Taking the solution :solution back did not finish:',
    'reconcile_unchanged' => 'Check: unchanged — the previous release runs and none of the solution\'s content is on the site.',
    'reconcile_differs' => 'Check: differs — :left.',
];
