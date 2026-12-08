<?php

use Illuminate\Http\Request;

require getenv('OIDC_PACKAGE_ROOT') . '/vendor/autoload.php';

$app = require getenv('OIDC_SMOKE_PATH') . '/bootstrap/app.php';
$app->handleRequest(Request::capture());
