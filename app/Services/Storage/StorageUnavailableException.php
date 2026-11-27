<?php

namespace App\Services\Storage;

use RuntimeException;

/**
 * The backup storage could not take the archive (signed out, unreachable or refused the upload),
 * so the backup is not kept anywhere.
 */
class StorageUnavailableException extends RuntimeException {}
