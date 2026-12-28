<?php

namespace App\Os\Ai;

/** Een voorstel dat niet klopt; de uitleg gaat terug naar het model of de gebruiker. */
final class ActionException extends \RuntimeException
{
    /** @param  array{actie: int, factuur: ?int, veld: string}|null  $field  het veld waar het om gaat, als de gebruiker het voorstel zelf verbetert */
    public function __construct(string $message, public readonly ?array $field = null)
    {
        parent::__construct($message);
    }
}
