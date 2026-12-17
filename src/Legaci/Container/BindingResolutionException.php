<?php

namespace Legaci\Container;

use Psr\Container\ContainerExceptionInterface;
use RuntimeException;

class BindingResolutionException extends RuntimeException implements ContainerExceptionInterface
{
}
