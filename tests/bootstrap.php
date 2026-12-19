<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

// codeit/base swallows SQL errors unless DEBUG is on: tests must see them.
define('DEBUG', true);
