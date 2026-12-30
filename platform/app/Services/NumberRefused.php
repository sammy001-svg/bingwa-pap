<?php

namespace App\Services;

/** The number itself is the problem, such as one with a wrong digit. Trying again will not help. */
class NumberRefused extends SmsFailed {}
