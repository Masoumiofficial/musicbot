<?php
/** Convenient, authenticated entry point for the unified publication dashboard. */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
bm_require_auth('AhangBan Music Studio');
header('Location: dashboard.php', true, 302);
exit;
