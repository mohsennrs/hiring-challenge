<?php

namespace App\Modules\ContactFinder\Services;

/**
 * Normalises a person name to a canonical lowercase form for comparison.
 *
 * Handles:
 * - Honorary prefixes (Dr., Mr., Ms., Mrs.)
 * - First-initial abbreviations  ("S. Murphy" ≈ "Sean Murphy")
 * - Common nickname expansions   ("Bob" ↔ "Robert", "Jeff" ↔ "Jeffrey")
 */
class NameNormaliser
{
    private const PREFIXES = ['dr.', 'mr.', 'ms.', 'mrs.', 'prof.'];

    /** Common nickname → canonical mapping */
    private const NICKNAMES = [
        'bob'   => 'robert',
        'rob'   => 'robert',
        'bill'  => 'william',
        'will'  => 'william',
        'jeff'  => 'jeffrey',
        'mike'  => 'michael',
        'jim'   => 'james',
        'tom'   => 'thomas',
        'dave'  => 'david',
        'dan'   => 'daniel',
        'dan.'  => 'daniel',
        'chris' => 'christopher',
        'kate'  => 'katherine',
        'katie' => 'katherine',
        'liz'   => 'elizabeth',
        'beth'  => 'elizabeth',
        'sue'   => 'susan',
        'tony'  => 'anthony',
        'joe'   => 'joseph',
        'joey'  => 'joseph',
    ];

    public function normalise(string $name): string
    {
        $name = mb_strtolower(trim($name));

        // Strip honorary prefixes
        foreach (self::PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix . ' ')) {
                $name = ltrim(substr($name, strlen($prefix)));
            }
        }

        $parts = preg_split('/\s+/', trim($name));

        $parts = array_map(function (string $part) {
            // Expand nickname if known
            $stripped = rtrim($part, '.,');
            if (isset(self::NICKNAMES[$stripped])) {
                return self::NICKNAMES[$stripped];
            }
            return $part;
        }, $parts);

        return implode(' ', $parts);
    }

    /**
     * Returns true when two names plausibly refer to the same person.
     * Supports exact match, first-initial match, and nickname expansion.
     */
    public function isSamePerson(string $a, string $b): bool
    {
        if (empty($a) || empty($b)) {
            return false;
        }

        $na = $this->normalise($a);
        $nb = $this->normalise($b);

        if ($na === $nb) {
            return true;
        }

        $partsA = explode(' ', $na);
        $partsB = explode(' ', $nb);

        // Both must have at least a first and last name token
        if (count($partsA) < 2 || count($partsB) < 2) {
            return false;
        }

        $lastA = end($partsA);
        $lastB = end($partsB);
        $firstA = $partsA[0];
        $firstB = $partsB[0];

        if ($lastA !== $lastB) {
            return false;
        }

        // First-initial match: "s." ≈ "sean"
        $initialA = rtrim($firstA, '.');
        $initialB = rtrim($firstB, '.');

        if (strlen($initialA) === 1 && str_starts_with($initialB, $initialA)) {
            return true;
        }
        if (strlen($initialB) === 1 && str_starts_with($initialA, $initialB)) {
            return true;
        }

        return false;
    }
}
