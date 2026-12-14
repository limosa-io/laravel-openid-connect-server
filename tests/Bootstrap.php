<?php

if (!@include_once __DIR__ . '/../vendor/autoload.php') {
    $message = <<<MSG
You must set up the project dependencies, run the following commands:
> wget http://getcomposer.org/composer.phar
> php composer.phar install
MSG;

    exit($message);
}

chmod(dirname(__FILE__) . '/files/oauth-private.key', 0600);
chmod(__DIR__ . '/files/oauth-public.key', 0600);
