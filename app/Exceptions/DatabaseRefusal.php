<?php

namespace App\Exceptions;

use RuntimeException;

/** The database refused a step. The message is the database's own wording. */
class DatabaseRefusal extends RuntimeException {}
