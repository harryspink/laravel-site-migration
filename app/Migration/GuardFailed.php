<?php

namespace App\Migration;

use RuntimeException;

/** A safety condition a step depends on does not hold; the step must not run. */
class GuardFailed extends RuntimeException {}
