<?php

namespace App\Service;

use App\Contact\CountryCallingCodes;
use App\Entity\Enum\FormFieldType;
use App\Entity\OnePage;

/**
 * Vérifie un envoi d'après les champs déclarés dans l'admin (OnePage::$formFields).
 * Ce qui n'est pas déclaré est ignoré.
 */
final class OnePageFormValidator
{
    /**
     * @param array<array-key, mixed> $input
     *
     * @return array<string, string> nom du champ => réponse, sans les champs laissés vides
     *
     * @throws \InvalidArgumentException avec un message à montrer au visiteur
     */
    public function validate(OnePage $page, array $input): array
    {
        $answers = [];
        foreach ($page->getFormFields() as $field) {
            $answer = $this->answer($field, $input[$field['name']] ?? '');
            if ('' !== $answer) {
                $answers[$field['name']] = $answer;
            } elseif ($field['required']) {
                throw new \InvalidArgumentException(\sprintf('« %s » : ce champ est obligatoire.', $field['label']));
            }
        }

        return $answers;
    }

    /** @param array{name: string, label: string, type: string, required: bool, options: list<string>, maxLength: ?int} $field */
    private function answer(array $field, mixed $raw): string
    {
        $type = FormFieldType::from($field['type']);
        $invalid = new \InvalidArgumentException(\sprintf('« %s » : la réponse n\'est pas valide.', $field['label']));

        $values = FormFieldType::Choices === $type && \is_array($raw) ? $raw : [$raw];
        foreach ($values as $value) {
            if (!\is_scalar($value) || !mb_check_encoding((string) $value, 'UTF-8')) {
                throw $invalid;
            }
        }
        $values = array_filter(
            array_map(static fn (mixed $value): string => trim(str_replace(["\r\n", "\r"], "\n", (string) $value)), $values),
            static fn (string $value): bool => '' !== $value,
        );
        if ([] === $values) {
            return '';
        }

        if ($type->hasOptions()) {
            if ([] !== array_diff($values, $field['options'])) {
                throw $invalid;
            }

            return implode(', ', array_unique($values));
        }

        $value = reset($values);
        if (FormFieldType::Checkbox === $type) {
            return \in_array(mb_strtolower($value), ['0', 'false', 'non'], true) ? '' : 'Oui';
        }

        $max = $field['maxLength'] ?? $type->defaultMaxLength();
        if (mb_strlen($value) > $max) {
            throw new \InvalidArgumentException(\sprintf('« %s » : %d caractères au maximum.', $field['label'], $max));
        }

        if (FormFieldType::Email === $type && false === filter_var($value, \FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException(\sprintf('« %s » : vérifiez l\'adresse e-mail.', $field['label']));
        }

        return FormFieldType::Phone === $type ? $this->phone($value, $field['label']) : $value;
    }

    /** Numéro saisi librement : « +229 01… », « 00229… » ou « 01… », sans indicatif (Bénin). */
    private function phone(string $input, string $label): string
    {
        $digits = (string) preg_replace('/\D+/', '', $input);
        $number = match (true) {
            str_starts_with($input, '+') => '+'.$digits,
            str_starts_with($digits, '00') => '+'.substr($digits, 2),
            // « 229 01 00 00 00 00 » : l'indicatif, sans le « + ».
            13 === \strlen($digits) && str_starts_with($digits, '229') => '+'.$digits,
            default => CountryCallingCodes::DEFAULT.$digits,
        };

        // Au Bénin : 10 chiffres, ou 8 pour qui donne encore l'ancien format.
        if (str_starts_with($number, '+229') && !\in_array(\strlen($number), [12, 14], true)) {
            throw new \InvalidArgumentException(\sprintf('« %s » : un numéro béninois compte 10 chiffres.', $label));
        }
        if (1 !== preg_match('/^\+\d{9,19}$/', $number)) {
            throw new \InvalidArgumentException(\sprintf('« %s » : vérifiez le numéro.', $label));
        }

        return $number;
    }
}
