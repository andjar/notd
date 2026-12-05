<?php
// Copy to config.local.php and change what you need. config.local.php is never committed.
// Every setting can also come from the environment as NOTD_<KEY>, e.g. NOTD_DATA_DIR.
return [
    // Where the database and files live. $NOTD_DATA_DIR overrides it.
    'data_dir' => __DIR__ . '/data',

    // The time zone days and hours are read in (journal days, feed items, e-mails). Without it, PHP's
    // date.timezone, often UTC.
    // 'timezone' => 'Europe/Oslo',

    // The password other devices log in with, as a hash. Set it with: php tools/password.php
    // 'password_hash' => '$2y$10$...',

    // The capture plugin: the page captures go to when you pick "Inbox". See docs/content/docs/plugins/capture.md.
    // 'capture_page' => 'Inbox',
    // The zotero plugin: where Zotero's local API is (on this computer only), and which library to read
    // ('users/0' is your own; a group is 'groups/<number>'). See docs/content/docs/plugins/zotero.md.
    // 'zotero_url' => 'http://127.0.0.1:23119',
    // 'zotero_library' => 'users/0',
];
