<?php

/** @var Legaci\Routing\Router $router */
$router->get('/ping', fn () => 'pong')->name('ping');
