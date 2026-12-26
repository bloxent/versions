<?php

declare(strict_types=1);

namespace Versions;

use RuntimeException;

/** This worker stood still for so long that another one has the change in hand. It must not touch anything any more. */
final class Overtaken extends RuntimeException {}
