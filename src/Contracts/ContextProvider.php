<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Contracts;

use Deinte\SupportChat\Data\VisitorContext;
use Illuminate\Http\Request;

interface ContextProvider
{
    /** $pageUrl is the page the visitor is on (the widget sends it; null when unknown). */
    public function resolve(Request $request, ?string $pageUrl = null): VisitorContext;
}
