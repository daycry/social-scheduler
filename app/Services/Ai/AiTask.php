<?php

namespace App\Services\Ai;

enum AiTask: string
{
    case Suggest = 'suggest';
    case Refine = 'refine';
    case Schedule = 'schedule';
    case Adapt = 'adapt';
    case Plan = 'plan';
    case Copy = 'copy';
    case Fill = 'fill';
    case Translate = 'translate';
    case Alt = 'alt';
    case Digest = 'digest';

    // Una propiedad breve y obligatoria tras el texto evita que Claude corte la lista tras el primer elemento.
    public function schema(): array
    {
        $string = ['type' => 'string'];
        $integer = ['type' => 'integer'];
        $strings = self::listOf($string);
        $text = self::object(['text' => $string]);
        $identifiedText = self::listOf(self::object(['text' => $string, 'id' => $string]));

        return match ($this) {
            self::Suggest, self::Refine => self::object(['options' => self::listOf(self::object(['text' => $string, 'orden' => $integer]))]),
            self::Schedule => self::object(['datetime' => ['type' => ['string', 'null']], 'networks' => $strings]),
            self::Adapt => self::object(['versions' => $identifiedText]),
            self::Plan => self::object(['items' => self::listOf(self::object([
                'text' => $string, 'datetime' => $string, 'has_time' => ['type' => 'boolean'], 'accounts' => $strings,
            ]))]),
            self::Copy => self::object(['headlines' => $strings, 'copies' => $strings]),
            self::Fill => self::object(['filas' => self::listOf(self::object([
                'valores' => self::listOf(self::object(['texto' => $string, 'campo' => $string])),
                'elemento' => $integer,
            ]))]),
            self::Translate => self::object(['cues' => $identifiedText]),
            self::Alt, self::Digest => $text,
        };
    }

    private static function object(array $properties): array
    {
        return ['type' => 'object', 'properties' => $properties, 'required' => array_keys($properties), 'additionalProperties' => false];
    }

    private static function listOf(array $item): array
    {
        return ['type' => 'array', 'items' => $item];
    }
}
