<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Support;

use Deinte\SupportChat\Contracts\ContextProvider;
use Deinte\SupportChat\Data\VisitorContext;
use Illuminate\Http\Request;

/** Everyone is anonymous. Bind your own ContextProvider to identify visitors. */
final class NullContextProvider implements ContextProvider
{
    public function resolve(Request $request, ?string $pageUrl = null): VisitorContext
    {
        return new VisitorContext;
    }
}
