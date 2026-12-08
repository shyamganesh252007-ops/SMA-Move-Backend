<?php
declare(strict_types=1);

namespace SmaMove\Middleware;

require_once dirname(__DIR__) . '/utils/rate_limiter.php';

use SmaMove\Utils\RateLimiter as UtilRateLimiter;

class RateLimiter extends UtilRateLimiter {}
