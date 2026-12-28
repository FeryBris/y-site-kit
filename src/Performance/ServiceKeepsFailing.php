<?php

namespace YSiteKit\Performance;

use RuntimeException;

/** Another service's calls failed several times in a row (HttpCalls). */
final class ServiceKeepsFailing extends RuntimeException {}
