<?php

namespace App\Support\Images;

use RuntimeException;

/**
 * The structure of an image does not follow its format, so nobody can say which parts of
 * the file are metadata.
 */
class UnreadableImage extends RuntimeException {}
