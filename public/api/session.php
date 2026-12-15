<?php
// GET: is the browser logged in?
require __DIR__ . '/_bootstrap.php';

json_out(['loggedIn' => is_logged_in()]);
