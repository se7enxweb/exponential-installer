<?php

declare(strict_types=1);

namespace Exponential\Installer\Ui;

/** A screen was left with a back key (Esc, Backspace, Left, Alt+Left): the caller returns to the previous one. */
final class GoBack extends \RuntimeException
{
}
