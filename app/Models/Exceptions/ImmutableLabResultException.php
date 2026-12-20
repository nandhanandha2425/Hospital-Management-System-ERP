<?php

namespace App\Models\Exceptions;

use LogicException;

/**
 * Thrown when code tries to change a lab result version outside the allowed
 * transitions (docs/lab-results.md): approved, returned and superseded rows
 * are frozen; the only changes ever made to an approved row are the one-time
 * release to the patient and the controlled `approved -> superseded` flip once
 * a newer version is approved.
 */
final class ImmutableLabResultException extends LogicException
{
    public static function frozen(string $status): self
    {
        return new self("A {$status} lab result cannot be changed. Amend it to add a new version instead.");
    }

    public static function field(string $field): self
    {
        return new self("Lab result field '{$field}' is fixed once entered.");
    }

    public static function supersede(): self
    {
        return new self('An approved lab result can only become superseded after a newer version of the same test is approved.');
    }

    public static function transition(string $from, string $to): self
    {
        return new self("A lab result cannot move from {$from} to {$to}.");
    }

    public static function selfApproval(): self
    {
        return new self('A lab result cannot be approved by the person who entered it.');
    }

    public static function delete(): self
    {
        return new self('Lab results are never deleted.');
    }

    public static function releaseNotApproved(): self
    {
        return new self('Only an approved lab result can be released to the patient.');
    }

    public static function incompleteRelease(): self
    {
        return new self('A release to the patient must record who released the result and when.');
    }
}
