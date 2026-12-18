<?php

declare(strict_types=1);

namespace App\Gateway\Config;

use RuntimeException;

/**
 * Something wrong in the configuration, said as a plain sentence for the user.
 */
final class ConfigProblem extends RuntimeException {}
