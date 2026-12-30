<?php

declare(strict_types=1);

namespace Baka\Support;

use Illuminate\Support\Str as IlluminateStr;

class Str extends IlluminateStr
{
    public const int BROADCAST_CHANNEL_MAX_LENGTH = 164;

    /** 2^53 - 1: the largest integer a JSON consumer in JavaScript holds exactly. */
    public const int JSON_SAFE_INTEGER_MAX = 9007199254740991;

    /**
     * Given a string remove all any special characters.
     */
    public static function cleanup(string $string): string
    {
        return preg_replace("/[^a-zA-Z0-9_\s]/", '', $string);
    }

    /**
     * Given a json string decode it into array.
     */
    public static function jsonToArray(mixed $string): mixed
    {
        // phpredis serializes scalars, so a custom field written as an int comes back from the hash
        // as an int and never reaches the string guards below.
        if (is_int($string) && self::isBeyondJsonSafeInteger($string)) {
            return (string) $string;
        }

        if (! is_string($string) || ! self::isJson($string)) {
            return $string;
        }

        $decoded = json_decode($string, true);

        // A bare number is valid JSON; keep the string when decoding lost precision (OAuth ids, 64-bit ids).
        if ((is_int($decoded) || is_float($decoded)) && json_encode($decoded) !== $string) {
            return $string;
        }

        if (is_int($decoded) && self::isBeyondJsonSafeInteger($decoded)) {
            return $string;
        }

        return $decoded;
    }

    /**
     * The API emits an int as a JSON number and JavaScript parses it into a double, so a 19-digit
     * Zoho id that PHP holds exactly loses its low digits in the browser.
     */
    public static function isBeyondJsonSafeInteger(int $value): bool
    {
        return abs($value) > self::JSON_SAFE_INTEGER_MAX;
    }

    /**
     * Generate none-unicode slugs for simple parsing.
     */
    public static function simpleSlug(string $string): string
    {
        return strtolower(trim(preg_replace('/[^A-Za-z0-9-]+/', '-', $string)));
    }

    /**
     * Strip all non-digit characters from a string.
     * Useful for normalizing phone numbers, EINs, SSNs, ZIPs, etc.
     */
    public static function digitsOnly(?string $value): string
    {
        return $value === null ? '' : ((string) preg_replace('/\D+/', '', $value));
    }

    /**
     * Digits with nothing but punctuation around them. A value with a letter in it is something
     * else (a name, a vendor's id), however many digits it carries.
     */
    public static function isPhoneLike(?string $value): bool
    {
        return self::digitsOnly($value) !== '' && preg_match('/\p{L}/u', (string) $value) !== 1;
    }

    public static function sanitizePhoneNumber(?string $phone = null): string
    {
        return self::digitsOnly($phone);
    }

    public static function cleanJsonString(string $json): string
    {
        return (string) preg_replace('/\s+/', ' ', trim($json));
    }

    public static function normalizePhoneNumber(string $phone): string
    {
        return (string) preg_replace('/^\+?1/', '', $phone);
    }

    /**
     * Typesense matches whole tokens by prefix, so `18095551234` is never found by `8095551234`:
     * an 11-digit NANP number is indexed in its national form too.
     *
     * @return list<string>
     */
    public static function phoneSearchTerms(?string $phone): array
    {
        $digits = self::digitsOnly($phone);

        if ($digits === '') {
            return [];
        }

        $national = strlen($digits) === 11 && str_starts_with($digits, '1') ? substr($digits, 1) : $digits;

        return array_values(array_unique([$digits, $national]));
    }

    /**
     * Typesense splits `809-555-1234` into three tokens that never match the digits-only phones in
     * the index, so a query shaped like a phone number is searched as its digits.
     */
    public static function phoneSearchQuery(string $query): string
    {
        $digits = self::digitsOnly($query);

        return preg_match('/^[\d\s().+-]+$/', trim($query)) === 1 && strlen($digits) >= 7 ? $digits : $query;
    }

    /**
     * Ensure a phone number has the international '+' prefix (E.164 format) for API calls.
     */
    public static function ensurePhonePrefix(string $phone): string
    {
        $phone = ltrim($phone);

        if (! self::startsWith($phone, '+')) {
            $phone = '+' . $phone;
        }

        return $phone;
    }

    /**
     * Convert a phone number to strict E.164 (digits-only with leading '+').
     * Assumes 10-digit numbers belong to the given default country code (US/DR by default).
     */
    public static function toE164(?string $phone, string $defaultCountryCode = '1'): string
    {
        $digits = self::digitsOnly($phone);

        if ($digits === '') {
            return '';
        }

        if (strlen($digits) === 10) {
            return '+' . $defaultCountryCode . $digits;
        }

        return '+' . $digits;
    }

    /**
     * E.164 for a US, Canadian or Caribbean `+1` number, null for anything else. Unlike toE164(), eleven
     * digits that do not open with a 1 are refused instead of becoming a number in another country.
     */
    public static function toNanpE164(?string $phone): ?string
    {
        return preg_match('/^1?([2-9]\d{2}[2-9]\d{6})$/', self::digitsOnly($phone), $match) === 1
            ? '+1' . $match[1]
            : null;
    }

    /**
     * Whether `$phone` is already strict E.164: a '+', a non-zero country code, 7 to 15 digits in all.
     * toE164() formats; this checks, for a number a carrier will be asked to dial as is.
     */
    public static function isE164(?string $phone): bool
    {
        return preg_match('/^\+[1-9]\d{6,14}$/', (string) $phone) === 1;
    }

    /**
     * A value used literally inside a SQL LIKE pattern: its own `%` and `_` would otherwise match as
     * wildcards, so "my_app" also finds "my-app".
     */
    public static function escapeLike(string $value): string
    {
        return addcslashes($value, '%_\\');
    }

    /**
     * Trim a value, treating a blank result as absent. Prefer this over `trim($x) ?: null`, which is
     * falsy-based and so turns the meaningful string "0" into null.
     */
    public static function trimToNull(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    public static function maskEmail(string $email): string
    {
        $parts = explode('@', trim($email), 2);

        if (count($parts) !== 2 || $parts[0] === '') {
            return '***';
        }

        return mb_substr($parts[0], 0, 1) . '***@' . $parts[1];
    }

    /**
     * For showing people their own address: `ab•••yz@domain.com`, or `a•••@domain.com` when the part
     * before the @ is under six characters. The dots are always three, so the length does not show.
     */
    public static function maskEmailKeepingEnds(string $email): string
    {
        $name = self::beforeLast($email, '@');
        $masked = mb_strlen($name) < 6
            ? mb_substr($name, 0, 1) . '•••'
            : mb_substr($name, 0, 2) . '•••' . mb_substr($name, -2);

        return $masked . '@' . self::afterLast($email, '@');
    }

    /**
     * Compares keys however a form spells them: `Do_you_have_a_Co_Applicant_1` and
     * `do-you-have-a-co-applicant1` are the same field.
     */
    public static function alphanumericLower(?string $value): string
    {
        return strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $value));
    }

    /**
     * What partner lead feeds send for a street they don't have, e.g. LendingTree's "Not Provided".
     */
    public static function isPlaceholderAddress(?string $value): bool
    {
        return (bool) preg_match(
            '/^(?:not\s+(?:provided|available|applicable|given)|n\s*\/?\s*a|none|unknown|null|undefined|tbd)$/i',
            rtrim(trim((string) $value), '. ')
        );
    }

    /**
     * A number written with separators (`131-79432-1`, `12.345.678`) is stored as its digits so it matches
     * however it was typed; anything carrying letters (`B12345678`, `GB123456789`) keeps its own form.
     * All zeros is the placeholder imports type for "unknown" (thousands of `000000000` RNCs), not an id.
     */
    public static function normalizeTaxId(string|int|null $value): ?string
    {
        $value = self::trimToNull($value === null ? null : (string) $value);
        if ($value === null) {
            return null;
        }

        if (preg_match('/^[\d\s.\-]+$/', $value) !== 1) {
            return $value;
        }

        $digits = self::digitsOnly($value);

        return trim($digits, '0') === '' ? null : $digits;
    }

    /**
     * `trimToNull` for a value of unknown type — a decoded JSON field, an `integrations.metadata` key, a
     * custom field, a GraphQL argument.
     *
     * Not `ScalarCoercionTrait::stringOrNull`, which casts whatever it is given and does not trim. Here a
     * non-string is absent rather than cast, so an array or an int never becomes a string that a caller
     * then reads as a URL or a token.
     */
    public static function trimmedStringOrNull(mixed $value): ?string
    {
        return self::trimToNull(is_string($value) ? $value : null);
    }

    public static function trimmedScalarOrNull(mixed $value): ?string
    {
        return self::trimToNull(is_scalar($value) ? (string) $value : null);
    }

    /**
     * Splits a comma-separated value into trimmed parts, dropping blanks — `"a, ,b"` → `['a', 'b']`.
     * The shape agent tools take for lists, since a tool schema can't safely declare an array of
     * scalars for every provider.
     *
     * @return list<string>
     */
    public static function commaList(?string $value): array
    {
        return array_values(array_filter(
            array_map(trim(...), explode(',', (string) $value)),
            static fn (string $part): bool => $part !== ''
        ));
    }

    /**
     * A configured recipient list — an env value, an app setting, or a JSON array — split on commas,
     * semicolons or whitespace, keeping only what is actually an address.
     *
     * @param string|array<array-key, mixed>|null $value
     * @return list<string>
     */
    public static function emailList(string|array|null $value): array
    {
        $candidates = is_array($value) ? $value : (preg_split('/[\s,;]+/', (string) $value) ?: []);

        return array_values(array_filter(
            array_map(static fn (mixed $email): string => trim(is_scalar($email) ? (string) $email : ''), $candidates),
            static fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false
        ));
    }

    /**
     * Curled and angled quotes as the plain ones, so text typed on a phone compares equal to the same
     * text typed on a keyboard.
     */
    public static function straightenQuotes(string $value): string
    {
        return strtr($value, [
            '“' => '"',
            '”' => '"',
            '„' => '"',
            '«' => '"',
            '»' => '"',
            '‘' => "'",
            '’' => "'",
        ]);
    }

    /**
     * Removes zero-width spaces, joiners and byte-order marks wherever they are: trim() and squish()
     * only drop them at the ends. For comparing text, not for showing it, since an emoji made of
     * several joined ones comes apart.
     */
    public static function stripZeroWidth(string $value): string
    {
        return (string) preg_replace('/[\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', '', $value);
    }

    /**
     * A text without the dots or the ellipsis it ends with, to compare one that was cut short with
     * the text it was cut from. Not `rtrim($value, '.…')`: that list is read as bytes, and the
     * ellipsis ends with the byte "æ" and "Ц" end with, so they are cut in half.
     */
    public static function withoutTrailingEllipsis(string $value): string
    {
        return trim((string) preg_replace('/[\s.…]+$/u', '', $value));
    }

    /**
     * Drops a leading UTF-8 byte-order mark, which Excel writes into CSV exports and which otherwise
     * sticks to the first header name ("\xEF\xBB\xBFVIN" never matches "VIN").
     */
    public static function stripBom(string $value): string
    {
        return str_starts_with($value, "\xEF\xBB\xBF") ? substr($value, 3) : $value;
    }

    /**
     * Text we did not write (an upload, a portal export) made safe for JSON and the database. What is
     * not already UTF-8 is read as Windows-1252, the encoding Excel and bank portals still export in;
     * scrubbing instead would turn every accented letter into "?".
     */
    public static function toUtf8(string $value): string
    {
        return mb_check_encoding($value, 'UTF-8')
            ? $value
            : mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
    }

    /**
     * Drops what XML 1.0 cannot carry (control characters, invalid UTF-8). DOM writes such a character
     * as a "&#11;" reference that no parser will load back, so the saved document is corrupt.
     */
    public static function stripInvalidXmlChars(string $value): string
    {
        if (! mb_check_encoding($value, 'UTF-8')) {
            $value = mb_scrub($value, 'UTF-8');
        }

        return (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value);
    }

    /**
     * Normalizes a value for case-insensitive comparison. Multibyte-safe on purpose: plain `strtolower`
     * leaves accented capitals untouched, so "ÚNICO" and "único" would never match.
     */
    public static function lowerTrim(?string $value): string
    {
        return mb_strtolower(trim((string) $value));
    }

    /**
     * Rich-text stored by an editor, flattened for somewhere that cannot render it — an LLM prompt, a
     * plain-text email, a log line.
     *
     * Block tags become newlines BEFORE the strip, because `strip_tags` alone welds neighbouring
     * blocks together: `<p>Santo Domingo.</p><p>Overview</p>` comes out `Santo Domingo.Overview`.
     *
     * Link text survives, the href does not: an editor writes
     * `<a target="_blank" rel="noopener noreferrer nofollow" href="...">1</a>` for a one-character
     * link, so flattening before any truncation is what stops the budget going on attributes.
     */
    public static function htmlToText(?string $html): string
    {
        $text = preg_replace('#<(br|/p|/div|/li|/h[1-6]|/tr)\b[^>]*>#i', "\n", (string) $html);
        $text = html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // Collapse the runs of blank lines the block substitution leaves behind, and the non-breaking
        // spaces editors emit, which survive as U+00A0 and read as stray characters downstream.
        $text = str_replace("\u{00A0}", ' ', $text);
        $text = preg_replace('/[ \t]+/', ' ', $text);

        return trim((string) preg_replace('/\n\s*\n\s*\n+/', "\n\n", (string) $text));
    }

    /**
     * The address out of a mailbox written as `Name <address>`, the form a From header carries, which
     * an API asking for an email address rejects. Anything else, a list of mailboxes included, comes back
     * trimmed and unchanged: picking one address out of a list would file it under the wrong person.
     */
    public static function bareEmail(string $value): string
    {
        if (preg_match_all('/<[^<>]*>/', $value) !== 1) {
            return trim($value);
        }

        return preg_match('/<([^<>\s]+@[^<>\s]+)>\s*$/', $value, $match) === 1 ? $match[1] : trim($value);
    }

    public static function sanitizeEmail(string $email): string
    {
        return str_replace(['@', '.'], ['-at-', '-dot-'], $email);
    }

    /**
     * Pusher throws `Invalid channel name` on any character outside `[A-Za-z0-9_\-=@,.;]` or a name
     * over 164 chars, so a channel name built from a slug or an email must pass through here first.
     */
    public static function sanitizeChannelName(string $name): string
    {
        $sanitized = (string) preg_replace('/[^A-Za-z0-9_\-=@,.;]/', '-', $name);

        if (strlen($sanitized) <= self::BROADCAST_CHANNEL_MAX_LENGTH) {
            return $sanitized;
        }

        // Hash the truncated tail so two long names sharing a prefix don't collapse onto the
        // same channel and leak each other's payloads.
        $suffix = '-' . substr(sha1($sanitized), 0, 8);

        return substr($sanitized, 0, self::BROADCAST_CHANNEL_MAX_LENGTH - strlen($suffix)) . $suffix;
    }

    /**
     * The filename a URL or path ends in, with any query string dropped.
     *
     * For naming a file in text a person or a model will read: a storage URL can carry a signature,
     * so echoing the whole thing spills credential material wherever that text is stored. Returns
     * `$fallback` when the URL carries no usable name.
     */
    public static function fileNameFromUrl(?string $url, string $fallback = ''): string
    {
        $path = parse_url((string) $url, PHP_URL_PATH);
        $name = is_string($path) ? trim(basename($path)) : '';

        return $name !== '' ? $name : $fallback;
    }

    /**
     * Split a full name string into firstname and lastname.
     * If firstname or lastname are already provided, returns them as-is.
     *
     * @return array{firstname: string, lastname: string}
     */
    public static function parseFullName(
        string $fullName,
        string $firstname = '',
        string $lastname = ''
    ): array {
        if ($firstname !== '' || $lastname !== '' || $fullName === '') {
            return ['firstname' => $firstname, 'lastname' => $lastname];
        }

        $parts = explode(' ', $fullName, 2);

        return [
            'firstname' => $parts[0],
            'lastname' => $parts[1] ?? '',
        ];
    }
}
