<?php

namespace App\Medical\Support;

use App\Support\TextFolding;

/**
 * Text folding for the medical search columns.
 *
 * Romanian medical paperwork is full of diacritics (ș, ț, ă, î, â) that people
 * rarely type when searching. Every searchable column stores a folded copy next
 * to the original so `reteta` finds `Rețetă` on both MySQL and SQLite. MySQL's
 * unicode collation folds diacritics on its own, SQLite's does not; folding on
 * write keeps the two engines behaving identically.
 */
final class OcrText
{
    /**
     * Fold text to lowercase ASCII for matching.
     */
    public static function fold(?string $text): string
    {
        return TextFolding::fold($text);
    }

    /**
     * Fold a list of words into a single search string.
     *
     * @param  iterable<string|null>  $parts
     */
    public static function foldAll(iterable $parts): string
    {
        return TextFolding::foldAll($parts);
    }
}
