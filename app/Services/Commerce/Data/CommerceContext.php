<?php

namespace App\Services\Commerce\Data;

use Illuminate\Contracts\Support\Arrayable;
use InvalidArgumentException;

/**
 * The shopper's language (ISO 639-1, lowercase) and country (ISO 3166-1 alpha-2,
 * uppercase). Either is null when the shopper didn't ask for one; providers then
 * leave it to the store's default. Providers use them for translated text and
 * per-country prices where the platform supports it.
 */
final readonly class CommerceContext implements Arrayable
{
    use SerializesData;

    private const COUNTRIES = 'AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW BY BZ '
        .'CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR '
        .'GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE JM JO JP '
        .'KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ '
        .'NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW '
        .'SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ '
        .'UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS XK YE YT ZA ZM ZW';

    public function __construct(
        public ?string $language = null,
        public ?string $country = null,
    ) {
        if ($language !== null && ! in_array($language, self::languages(), true)) {
            throw new InvalidArgumentException("Unsupported language [{$language}].");
        }

        if ($country !== null && ! self::isCountry($country)) {
            throw new InvalidArgumentException("Invalid country [{$country}].");
        }
    }

    /**
     * Languages a shopper may ask for: the ones the app supports (config yottocode.supported_languages).
     *
     * @return list<string>
     */
    public static function languages(): array
    {
        return array_keys(config('yottocode.supported_languages', ['en' => 'English']));
    }

    /**
     * ISO 3166-1 alpha-2 codes (plus XK, Kosovo), uppercase.
     */
    public static function isCountry(string $code): bool
    {
        return preg_match('/^[A-Z]{2}$/', $code) === 1 && str_contains(' '.self::COUNTRIES.' ', " {$code} ");
    }
}
