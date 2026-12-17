<?php

namespace App\Partners;

enum ImportStatus
{
    /** The days in the file were replaced. */
    case Imported;

    /** The same file was applied before, nothing was written. */
    case AlreadyImported;

    /** Validation only, nothing was written. */
    case DryRun;
}
