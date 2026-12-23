<?php

declare(strict_types=1);

namespace App\Catalogue;

use RuntimeException;

/** A film file Studio cannot use. The message is shown to the owner and says what to do next. */
final class FilmRefused extends RuntimeException {}
