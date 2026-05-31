<?php

declare(strict_types=1);

// Set the default timezone for every PHP process (CLI workers + web API).
// Loaded automatically via composer's "files" autoload, so it runs before any
// date() call. Reads APP_TIMEZONE from the environment when available, with a
// sensible default.
$tz = getenv('APP_TIMEZONE') ?: ($_ENV['APP_TIMEZONE'] ?? 'Asia/Tashkent');
date_default_timezone_set($tz);
