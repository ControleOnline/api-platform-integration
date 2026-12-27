<?php

declare(strict_types=1);

namespace ControleOnline\Service;

/*
 * Test-only stand-ins for services that live in controleonline/common. They are declared
 * ONLY when the real classes are not installed, i.e. in the framework-less CI step that
 * runs the controller tests. The controller tests only mock these, so empty shells are enough.
 */
if (!class_exists(DomainService::class)) {
    class DomainService
    {
        public function getDomain()
        {
            return null;
        }
    }
}

if (!class_exists(PeopleService::class)) {
    class PeopleService
    {
    }
}

if (!class_exists(DatabaseSwitchService::class)) {
    class DatabaseSwitchService
    {
    }
}
