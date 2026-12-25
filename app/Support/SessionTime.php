<?php

namespace App\Support;

class SessionTime
{
    /** @var array<string,int> */
    private array $ends = [];

    /** New seconds contributed by a session. Feed sessions in start order. */
    public function add(string $operator, int $start, int $stop): int
    {
        $covered = max($start, $this->ends[$operator] ?? $start);
        $this->ends[$operator] = max($covered, $stop);

        return $this->ends[$operator] - $covered;
    }

    public static function format(int $seconds): string
    {
        return sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
    }
}
