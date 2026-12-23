<?php

require __DIR__.'/../vendor/autoload.php';
require __DIR__.'/TestCase.php';

// As a Swoole worker does at start, before anything loads Laravel's own class.
\Laravel\Octane\Swoole\Coroutine\MutedModelEventDispatcher::replaceNullDispatcher();
