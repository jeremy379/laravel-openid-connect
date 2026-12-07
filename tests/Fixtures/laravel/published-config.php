<?php

$config = require getenv('OIDC_PACKAGE_ROOT') . '/src/Laravel/config/openid.php';
$config['forceHttps'] = env('OIDC_SMOKE_FORCE_HTTPS', true);
$config['routes']['discovery_url'] = env('OIDC_SMOKE_DISCOVERY_PATH', '/.well-known/openid-configuration');
$config['routes']['userinfo'] = true;

return $config;
