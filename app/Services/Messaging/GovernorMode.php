<?php

namespace App\Services\Messaging;

enum GovernorMode: string
{
    case Off = 'off';
    case Shadow = 'shadow';
    case Enforce = 'enforce';

    public function rank(): int
    {
        return match ($this) {
            self::Off => 0,
            self::Shadow => 1,
            self::Enforce => 2,
        };
    }

    public static function minimum(self ...$modes): self
    {
        $result = self::Enforce;
        foreach ($modes as $mode) {
            if ($mode->rank() < $result->rank()) {
                $result = $mode;
            }
        }

        return $result;
    }
}
