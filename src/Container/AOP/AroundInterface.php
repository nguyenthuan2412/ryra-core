<?php

namespace Ryra\Core\Container\AOP;

interface AroundInterface
{
    /**
     * Call $joinPoint->process() to run the next aspect / parent method.
     * If you don't call it, the original method will not run (eg, return results from cache).
     */
    public function process(ProceedingJoinPoint $joinPoint): mixed;
}
