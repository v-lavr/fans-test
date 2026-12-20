<?php

namespace App\Profiles\Contracts;

interface ProfileProviderInterface
{
    public function fetch(string $username): object;
}
