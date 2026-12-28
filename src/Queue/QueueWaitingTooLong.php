<?php

namespace YSiteKit\Queue;

use RuntimeException;

/** Reported (never thrown) by QueueWaitAlert: the queue's oldest job waits too long. */
final class QueueWaitingTooLong extends RuntimeException {}
