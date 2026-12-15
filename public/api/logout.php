<?php
// POST: log out.
require __DIR__ . '/_bootstrap.php';
require_method('POST');

start_session();
$_SESSION = [];
session_destroy();
json_out(['loggedIn' => false]);
