<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Testing;

use Deinte\SupportChat\Contracts\ContextProvider;
use Deinte\SupportChat\Data\VisitorContext;
use Illuminate\Http\Request;

/**
 * Returns whatever context the test sets. `FakeContextProvider::install()` binds it.
 */
final class FakeContextProvider implements ContextProvider
{
    /** @var array<int, string|null> the page URL passed to every resolve() call */
    public array $pageUrls = [];

    public function __construct(public VisitorContext $context = new VisitorContext) {}

    public static function install(VisitorContext $context = new VisitorContext): self
    {
        $fake = new self($context);
        app()->instance(ContextProvider::class, $fake);

        return $fake;
    }

    public function actingAs(VisitorContext $context): self
    {
        $this->context = $context;

        return $this;
    }

    public function resolve(Request $request, ?string $pageUrl = null): VisitorContext
    {
        $this->pageUrls[] = $pageUrl;

        return $this->context;
    }
}
