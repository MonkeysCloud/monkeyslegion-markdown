<?php
declare(strict_types=1);

namespace MonkeysLegion\Markdown;

/** A run of *, _ or ~ that may open or close emphasis. @internal */
final class Delimiter
{
    public readonly int $original;
    public string $before = '';
    public string $after = '';

    public function __construct(
        public readonly string $char,
        public int $count,
        public readonly bool $opens,
        public readonly bool $closes,
    ) {
        $this->original = $count;
    }

    public function matches(self $closer): bool
    {
        if ($this->char !== $closer->char || $this->count === 0) {
            return false;
        }
        if ($this->char === '~') {
            return $this->count === 2 && $closer->count === 2;
        }
        return !(($this->closes || $closer->opens)
            && ($this->original + $closer->original) % 3 === 0
            && ($this->original % 3 !== 0 || $closer->original % 3 !== 0));
    }
}
