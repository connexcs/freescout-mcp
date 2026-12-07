<?php

namespace Modules\McpServer\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\McpServer\Http\McpErrorResponseFactory;
use Modules\McpServer\Upgrade\UpgradeLock;

/** Answers 503 while mcpserver:upgrade is swapping the module directory. */
final class RejectDuringUpgrade
{
    private $errors;

    public function __construct(McpErrorResponseFactory $errors)
    {
        $this->errors = $errors;
    }

    public function handle(Request $request, Closure $next)
    {
        if (UpgradeLock::isSwapping(UpgradeLock::defaultPath())) {
            return $this->errors->upgrading($request, 30);
        }

        return $next($request);
    }
}
