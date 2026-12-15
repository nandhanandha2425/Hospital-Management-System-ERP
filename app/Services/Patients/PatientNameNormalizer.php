<?php

namespace App\Services\Patients;

use Illuminate\Support\Str;

/**
 * Turns a free-text patient name into the two search/dedup keys stored on
 * `patients`:
 *
 * - `normalize()` -> `name_normalized`: lower case ASCII letters, leading
 *   honorifics removed, punctuation removed, single spaces. Single-letter
 *   initials are moved to the end in alphabetical order, so "R. K. Sharma",
 *   "Sharma K.R." and "K R Sharma" all become "sharma k r".
 * - `phonetic()` -> `name_phonetic`: a lossy key tuned for Indian spelling
 *   variants (Verma/Varma, Mohammed/Muhammad/Mohd, Sharma/Sarma,
 *   Krishna/Krushna, aspirates th/dh/bh/kh/gh/sh -> t/d/b/k/g/s, ph -> f,
 *   w -> v, x -> ks, doubled letters). Each word is encoded on its own and
 *   the words are sorted, so "Sharma Ramesh" matches "Ramesh Sharma".
 *
 * The phonetic key drops non-leading vowels, so it deliberately over-matches
 * (Kiran/Karan collide). It is only used for "possible duplicate" warnings
 * together with gender and age, and for search recall; never for blocking.
 *
 * Pure functions, no I/O. Never log the input.
 */
class PatientNameNormalizer
{
    /** Stripped only at the start of the name: "Priya Kumari" keeps Kumari. */
    public const HONORIFICS = [
        'mr', 'mrs', 'ms', 'miss', 'mx', 'dr', 'shri', 'shree', 'smt', 'kumari', 'km', 'kum', 'master', 'prof',
    ];

    /** Common abbreviations expanded before phonetic encoding. */
    private const ABBREVIATIONS = [
        'md' => 'mohammed',
        'mohd' => 'mohammed',
        'mohamad' => 'mohammed',
    ];

    public function normalize(string $name): string
    {
        $ascii = Str::lower(Str::ascii($name));
        // Punctuation and digits become word breaks ("R.K.Sharma" -> "r k sharma").
        $ascii = (string) preg_replace('/[^a-z\s]+/', ' ', $ascii);
        $tokens = preg_split('/\s+/', trim($ascii), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        while (count($tokens) > 1 && in_array($tokens[0], self::HONORIFICS, true)) {
            array_shift($tokens);
        }

        $words = array_values(array_filter($tokens, fn (string $t) => strlen($t) > 1));
        $initials = array_values(array_filter($tokens, fn (string $t) => strlen($t) === 1));
        sort($initials, SORT_STRING);

        return mb_substr(implode(' ', [...$words, ...$initials]), 0, 150);
    }

    /** Phonetic key of a name (normalizes first; idempotent on normalized input). */
    public function phonetic(string $name): string
    {
        $codes = [];
        foreach (explode(' ', $this->normalize($name)) as $token) {
            $code = $this->encodeWord($token);
            if ($code !== '') {
                $codes[] = $code;
            }
        }
        sort($codes, SORT_STRING);

        return mb_substr(implode(' ', $codes), 0, 150);
    }

    /**
     * Phonetic codes of each word, for "word matches" in search.
     *
     * @return list<string>
     */
    public function phoneticTokens(string $name): array
    {
        $key = $this->phonetic($name);

        return $key === '' ? [] : array_values(array_unique(explode(' ', $key)));
    }

    /** Encode one lower-case a-z word. */
    public function encodeWord(string $word): string
    {
        $word = self::ABBREVIATIONS[$word] ?? $word;
        if ($word === '') {
            return '';
        }

        // Multi-letter clusters first (order matters).
        $w = strtr($word, [
            'ksh' => 'ks',
            'x' => 'ks',
            'ph' => 'f',
            'chh' => 'C',
            'ch' => 'C',
            'sh' => 's',
            'q' => 'k',
            'ck' => 'k',
            'w' => 'v',
            'z' => 'j',
        ]);
        $w = str_replace('c', 'k', $w);       // remaining c is hard (Chandra handled above as C)
        // Aspirates: an h after a consonant is dropped (th->t, dh->d, bh->b, kh->k, gh->g, jh->j).
        $w = (string) preg_replace('/([bdgjkprtCfsvlmn])h/', '$1', $w);

        // Leading vowel keeps a coarse class so Asha/Usha differ but Ishaan/Eshan match.
        $lead = '';
        if (preg_match('/^[aeiouy]/', $w) === 1 && $w[0] !== 'y') {
            $lead = match ($w[0]) {
                'a' => 'a',
                'e', 'i' => 'i',
                default => 'u',
            };
            $w = substr($w, 1);
        }

        // Non-leading vowels (and y after a consonant) are dropped: Verma/Varma, Krishna/Krushna.
        $body = (string) preg_replace('/[aeiou]/', '', $w);
        $body = (string) preg_replace('/(?<=.)y/', '', $body);
        // A final h after a vowel carries no sound (Shah/Sha).
        $body = (string) preg_replace('/h$/', '', $body);
        // Collapse doubled letters (Siddharth/Sidharth, Mohammed/Mohamed).
        $body = (string) preg_replace('/(.)\1+/', '$1', $body);

        return strtolower($lead.$body);
    }
}
