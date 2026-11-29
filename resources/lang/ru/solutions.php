<?php

declare(strict_types=1);

// larena:solution:check, :install, :rollback (§14 этап 4): слова плана и отказов; слова кодов причин — в integrity.php.
return [
    'planned' => 'Решение :solution :version можно поставить на этот сайт:',
    'refused' => 'Решение нельзя поставить на этот сайт, ничего не изменено:',
    'present' => 'уже установлен',
    'install' => 'будет установлен',
    'sitepack' => 'содержимое: :ref',
    'settings' => 'настройки: :keys',
    'rights_missing' => 'Решению нужны дополнения, которых у сайта нет:',
    'try' => 'Попробовать :days день|Попробовать :days дня|Попробовать :days дней',
    'buy' => 'Купить',
    'site_not_empty' => 'Сайт не пустой, решение ставится только на чистый сайт. Мешает:',
    'records' => ':count своя запись|:count свои записи|:count своих записей',
    'install_with' => 'Поставить: php artisan larena:solution:install <папка> --apply --actor=<ваш subject_ref>',
    'installed' => 'Решение :solution :version установлено.',
    'not_installed' => 'Решение :solution :version не установлено:',
    'failed_step' => 'Шаг «:step»: :reason',
    'rollback_plan' => 'Откат решения :solution :version вернёт сайт к копии, сделанной перед установкой: код (:from → :to), база и файлы.',
    'rollback_loses' => 'Записи, сделанные после установки, пропадут.',
    // :id, не :solution — иначе Laravel заменит его и внутри имени команды larena:solution:rollback.
    'rollback_with' => 'Откатить: php artisan larena:solution:rollback :id --apply --actor=<ваш subject_ref>',
    'rollback_refused' => 'Решение :solution откатить нельзя:',
    'rolled_back' => 'Решение :solution :version откачено: сайт снова такой, каким был до установки.',
    'rollback_failed' => 'Откат решения :solution не закончился:',
    'reconcile_unchanged' => 'Сверка: без изменений — работает прежний выпуск, содержимого решения на сайте нет.',
    'reconcile_differs' => 'Сверка: есть отличия — :left.',
];
