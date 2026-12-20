<?php

namespace App\Services\Plan;

/**
 * Thrown when plan quota catalog cannot be loaded (fail closed).
 */
class PlanQuotaUnavailableException extends \RuntimeException
{
}
