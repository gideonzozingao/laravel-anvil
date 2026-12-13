<?php

declare(strict_types=1);

namespace Zuqongtech\LaravelAnvil\Generators\OpenApi;

use Illuminate\Support\Str;
use Zuqongtech\LaravelAnvil\Contracts\Generator;
use Zuqongtech\LaravelAnvil\Generators\OpenApi\Concerns\ResolvesSpecOptions;
use Zuqongtech\LaravelAnvil\Support\GenerationOptions;
use Zuqongtech\LaravelAnvil\Support\ModelMetadata;
use Zuqongtech\LaravelAnvil\Support\OpenApiLocator;

/**
 * Assembles the root OpenAPI 3.1 specification document.
 *
 * Per-model pass (generate) drives the schema + path generators. The
 * finalization pass (finalize) writes the root document once and optionally
 * publishes Swagger UI.
 *
 * Split-file mode references external files via JSON-Pointer fragments that
 * target the real inner key of each file; single-file mode inlines everything.
 *
 * Everything is written under the version directory resolved by OpenApiLocator,
 * so v1 and v2 specs coexist and are served independently.
 */
final class OpenApiRootGenerator implements Generator
{
    use ResolvesSpecOptions;

    /** @var array<string, array<string, mixed>> Accumulated schemas (single-file mode) */
    private array $mergedSchemas = [];

    /** @var array<string, array<string, mixed>> Accumulated paths (single-file mode) */
    private array $mergedPaths = [];

    /** @var list<string> Tags collected across all models */
    private array $collectedTags = [];

    #[\Override]
    public function supports(GenerationOptions $options): bool
    {
        return $this->specEnabled($options);
    }

    /**
     * @psalm-return 'OpenApiRoot'
     */
    #[\Override]
    public function getName(): string
    {
        return 'OpenApiRoot';
    }

    /**
     * @psalm-return list<mixed>
     */
    #[\Override]
    public function generate(ModelMetadata $meta, GenerationOptions $options): array
    {
        $splitFiles = $this->splitFiles();
        $results = [];

        $this->collectedTags[] = Str::headline(Str::plural($meta->model));

        $schemaResults = $this->schemaGenerator->generate($meta, $options);
        foreach ($schemaResults as $result) {
            if (! $splitFiles && isset($result['schema_key'])) {
                $this->mergedSchemas[$result['schema_key']] = $result['schema_def'];
            }
            $results[] = $result;
        }

        $pathResults = $this->pathGenerator->generate($meta, $options);
        foreach ($pathResults as $result) {
            if (! $splitFiles && isset($result['path_key'])) {
                $this->mergedPaths[$result['path_key']] = $result['path_def'];
            }
            $results[] = $result;
        }

        return $results;
    }

    // -----------------------------------------------------------------------
    // Finalization — write the root spec once, after every model is processed
    // -----------------------------------------------------------------------

    // -----------------------------------------------------------------------
    // Root spec builders
    // -----------------------------------------------------------------------

    // -----------------------------------------------------------------------
    // Split-file ref helpers
    // -----------------------------------------------------------------------

    // -----------------------------------------------------------------------
    // Shared reusable components
    // -----------------------------------------------------------------------

    // -----------------------------------------------------------------------
    // Swagger UI publisher (static file mode — see DocsController for serving)
    // -----------------------------------------------------------------------
}
