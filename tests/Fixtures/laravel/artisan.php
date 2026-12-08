<?php

use Symfony\Component\Console\Input\ArgvInput;

require getenv('OIDC_PACKAGE_ROOT') . '/vendor/autoload.php';

$app = require getenv('OIDC_SMOKE_PATH') . '/bootstrap/app.php';

exit($app->handleCommand(new ArgvInput()));
