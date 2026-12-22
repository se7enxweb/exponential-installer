<?php

declare(strict_types=1);

namespace Exponential\Installer\Step\Action;

/** The prebuilt Exponential bundle could not be downloaded (not found, no connection); Composer is used instead. */
final class BundleUnavailable extends \RuntimeException
{
}
