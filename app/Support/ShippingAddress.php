<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

/** 商城、收款页和手工下单共用的美加收货地址规则。 */
final class ShippingAddress
{
    /** @param  array<string, mixed>  $address */
    private static function postalField(array $address): string
    {
        return blank($address['zip'] ?? null) && array_key_exists('postal_code', $address) ? 'postal_code' : 'zip';
    }

    /**
     * @param  array<string, mixed>  $address
     * @return array<string, mixed>
     */
    public static function normalize(array $address): array
    {
        $zip = $address[self::postalField($address)] ?? null;
        $address['zip'] = $zip;
        $country = is_string($address['country'] ?? null) ? strtoupper(trim($address['country'])) : null;
        if (! in_array($country, ['US', 'CA'], true)) {
            return $address;
        }

        $address['country'] = $country;
        if (is_string($address['state'] ?? null)) {
            $address['state'] = strtoupper(trim($address['state']));
        }
        if (is_string($zip)) {
            $zip = strtoupper(trim($zip));
            if ($country === 'US' && preg_match('/^[0-9]{9}$/D', $zip)) {
                $zip = substr($zip, 0, 5).'-'.substr($zip, 5);
            } elseif ($country === 'CA' && preg_match('/^[A-Z][0-9][A-Z][0-9][A-Z][0-9]$/D', $zip)) {
                $zip = substr($zip, 0, 3).' '.substr($zip, 3);
            }
            $address['zip'] = $zip === '' ? null : $zip;
        }

        return $address;
    }

    /**
     * @param  array<string, mixed>  $address
     * @return array<string, string>
     */
    public static function errors(array $address, ?string $locale = null, bool $requirePostalCode = true): array
    {
        $field = self::postalField($address);
        $address = self::normalize($address);
        $country = $address['country'] ?? null;
        if (! in_array($country, ['US', 'CA'], true)) {
            return [];
        }

        $state = $address['state'] ?? null;
        $zip = $address['zip'];
        $errors = [];
        if (! is_string($state) || ! isset(CheckoutAddress::stateRules()[$country][$state])) {
            $errors['state'] = __("shipping_address.{$country}.state", [], $locale);
        }

        if (! $requirePostalCode && $zip === null) {
            return $errors;
        }

        $pattern = $country === 'US'
            ? '/^[0-9]{5}(-[0-9]{4})?$/D'
            : '/^[ABCEGHJKLMNPRSTVXY][0-9][ABCEGHJKLMNPRSTVWXYZ] [0-9][ABCEGHJKLMNPRSTVWXYZ][0-9]$/D';
        if (! is_string($zip) || ! preg_match($pattern, $zip)) {
            $errors[$field] = __("shipping_address.{$country}.zip", [], $locale);
        }

        return $errors;
    }

    /**
     * 服务直接建单和历史快照补建都要核对实际使用的地址。
     *
     * @param  array<string, mixed>  $data
     * @return array{shipping_country: string, shipping_state: ?string, shipping_zip: ?string}
     */
    public static function validatedOrderFields(array $data, string $source, bool $saved): array
    {
        $address = [
            'country' => $data['shipping_country'],
            'state' => $data['shipping_state'] ?? null,
            'zip' => $data['shipping_zip'] ?? null,
        ];

        $errors = self::errors($address, requirePostalCode: $source !== 'api');
        if ($errors !== []) {
            $messages = $saved ? ['shipping_address' => __('shipping_address.saved')] : [];
            foreach ($errors as $field => $message) {
                $messages['shipping_address.'.$field] = $message;
            }

            throw ValidationException::withMessages($messages);
        }

        $address = self::normalize($address);

        return [
            'shipping_country' => $address['country'],
            'shipping_state' => $address['state'],
            'shipping_zip' => $address['zip'],
        ];
    }
}
