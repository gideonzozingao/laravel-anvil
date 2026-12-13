<?php

declare(strict_types=1);

namespace Zuqongtech\LaravelAnvil\Support\Client;

use Illuminate\Support\Str;

/**
 * Every name the client generator emits, in one place.
 *
 * The command this replaces built names inline with `'list'.$model.'s'`, which
 * is correct for `Post` and wrong for most other things:
 *
 *   Category  -> listCategorys   (want listCategories)
 *   Status    -> listStatuss     (want listStatuses)
 *   Person    -> listPersons     (want listPeople)
 *
 * Worse, the module name used `Str::plural(Str::kebab($model))` — a *correct*
 * pluralisation — so the barrel exported `./categories` while the function
 * inside it was `listCategorys`. Two pluralisation strategies in one file.
 * There is now one.
 */
final readonly class ClientNaming {}
