<?php
/**
 * GetPayIn signatures, version 1 and version 2.
 *
 * Pure functions with no WordPress dependency: the one place the signing and verifying
 * contract lives, for the requests the plugin sends and for the browser returns and
 * webhooks it receives.
 *
 * @package GetPayIn_WooCommerce
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Builds and verifies GetPayIn signatures.
 *
 * Version 1 is base64( hmac_sha256( values joined with nothing between them, hash_token ) ).
 *
 * Version 2 signs the text
 *
 *     <context>[:<operation>]\n<field>=<value>\n<field>=<value>...
 *
 * with the fields in ascending name order, each value stringified (null as empty, booleans as
 * 1 and 0) and escaped (a backslash becomes \\, a newline \n, a carriage return \r), so a value
 * can never introduce a separator and one signed message cannot read as another. The context
 * (`request`, `redirect`, `webhook`) keeps a signature made for one purpose from verifying as
 * another, and a request names its operation (the operation name, for example
 * `integration.v2.init`) after the context.
 */
class Paylink_Signature {

    const CONTEXT_REQUEST  = 'request';
    const CONTEXT_REDIRECT = 'redirect';
    const CONTEXT_WEBHOOK  = 'webhook';

    /**
     * The four fields every browser return and webhook signs, in this order.
     *
     * @var string[]
     */
    const CORE_FIELDS = array('success', 'invoice_id', 'invoice_status', 'message');

    /**
     * The invisible characters GetPayIn trims beside whitespace from every value it receives.
     *
     * @var string
     */
    const INVISIBLE_CHARACTERS = '\x{0009}\x{0020}\x{00A0}\x{00AD}\x{034F}\x{061C}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180E}\x{2000}\x{2001}\x{2002}\x{2003}\x{2004}\x{2005}\x{2006}\x{2007}\x{2008}\x{2009}\x{200A}\x{200B}\x{200C}\x{200D}\x{200E}\x{200F}\x{202F}\x{205F}\x{2060}\x{2061}\x{2062}\x{2063}\x{2064}\x{2065}\x{206A}\x{206B}\x{206C}\x{206D}\x{206E}\x{206F}\x{3000}\x{2800}\x{3164}\x{FEFF}\x{FFA0}\x{1D159}\x{1D173}\x{1D174}\x{1D175}\x{1D176}\x{1D177}\x{1D178}\x{1D179}\x{1D17A}\x{E0020}';

    /**
     * The values `invoice_status` takes: the invoice's paid status, or its authorization status
     * in capitals while it is unpaid. No value is the start of another, so where the status ends
     * and the message begins is fixed.
     *
     * @var string[]
     */
    const INVOICE_STATUSES = array(
        'UNPAID',
        'PARTIALLY_PAID',
        'PARTIALLY_CAPTURED',
        'PAID',
        'VOIDED',
        'REVERSED',
        'REFUNDED',
        'PARTIALLY_REFUNDED',
        'AUTHORIZED',
        'CAPTURED',
    );

    /**
     * Fields a webhook signs after the core four, when its body carries them: the subscription
     * block, the card-saving block and the merchant's own reference. Version 1 takes them in the
     * order they appear in the body.
     *
     * @var string[]
     */
    const WEBHOOK_EXTRA_FIELDS = array(
        'mandate_id',
        'external_reference',
        'subscription_status',
        'tokenization_id',
        'card_token',
        'card_brand',
        'card_last4',
        'card_exp_month',
        'card_exp_year',
    );

    /**
     * Fields a browser return signs after the core four. Everything else on the link (`state`,
     * `auth_code`, `card_token`) is added after it is signed and is not covered.
     *
     * @var string[]
     */
    const REDIRECT_EXTRA_FIELDS = array('external_reference');

    /**
     * Stringify one value the way GetPayIn does: null as empty, booleans as 1 and 0, anything
     * not scalar as empty. Strings are returned as they are.
     *
     * @param mixed $value Raw value.
     * @return string
     */
    public static function stringify($value) {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Trim a value exactly as GetPayIn does: whitespace (`\s`), the invisible characters (no-break space, the left-to-right and right-to-left marks,
     * the Arabic letter mark, zero-width space, byte order mark, ideographic space and the
     * rest), and the default trim characters, at both ends and unicode aware. A value that is
     * only such characters becomes the empty string. A value that is not valid UTF-8 is trimmed
     * as plain `trim` does.
     *
     * @param string $value Value.
     * @return string
     */
    public static function trim($value) {
        $value      = (string) $value;
        $whitespace = '[\\s' . self::INVISIBLE_CHARACTERS . " \n\r\t\v\0" . ']';
        $trimmed    = preg_replace('~^' . $whitespace . '+|' . $whitespace . '(?<!' . $whitespace . $whitespace . ')' . $whitespace . '*+$~u', '', $value);

        return $trimmed === null ? trim($value) : $trimmed;
    }

    /**
     * Stringify and trim every value, as GetPayIn does with every value it receives before it
     * verifies a signature.
     *
     * @param array $fields Field map.
     * @return array<string,string>
     */
    public static function clean_fields(array $fields) {
        $clean = array();

        foreach ($fields as $name => $value) {
            $clean[(string) $name] = self::trim(self::stringify($value));
        }

        return $clean;
    }

    /**
     * Version 1 signature over values in the order given.
     *
     * @param array  $values Already stringified values, in signature order.
     * @param string $secret Hash token.
     * @return string
     */
    public static function v1(array $values, $secret) {
        return base64_encode(hash_hmac('sha256', implode('', $values), (string) $secret, true));
    }

    /**
     * The exact text version 2 signs.
     *
     * @param string $context   One of the CONTEXT_ constants.
     * @param array  $fields    Field map; sorted here, so the caller's order never matters.
     * @param string $operation Operation name of the endpoint, for a request.
     * @return string
     */
    public static function canonical_v2($context, array $fields, $operation = '') {
        ksort($fields);

        $lines = array($operation === '' ? $context : $context . ':' . $operation);

        foreach ($fields as $name => $value) {
            $lines[] = $name . '=' . str_replace(
                array('\\', "\n", "\r"),
                array('\\\\', '\\n', '\\r'),
                self::stringify($value)
            );
        }

        return implode("\n", $lines);
    }

    /**
     * Version 2 signature.
     *
     * @param string $context   One of the CONTEXT_ constants.
     * @param array  $fields    Field map.
     * @param string $secret    Hash token.
     * @param string $operation Operation name of the endpoint, for a request.
     * @return string
     */
    public static function v2($context, array $fields, $secret, $operation = '') {
        return base64_encode(hash_hmac('sha256', self::canonical_v2($context, $fields, $operation), (string) $secret, true));
    }

    /**
     * Both signatures of an outgoing request: the values are trimmed first, as GetPayIn trims
     * what it receives, and version 1 takes them in the order given (the documented field order)
     * while version 2 sorts them and adds the operation.
     *
     * @param array  $signed    Signed fields in the documented field order.
     * @param string $secret    Hash token.
     * @param string $operation Operation name of the endpoint.
     * @return array{fields: array<string,string>, signature: string, signature_v2: string}
     */
    public static function sign_request(array $signed, $secret, $operation) {
        $fields = self::clean_fields(self::expand_lists($signed));

        return array(
            'fields'       => $fields,
            'signature'    => self::v1(array_values($fields), $secret),
            'signature_v2' => self::v2(self::CONTEXT_REQUEST, $fields, $secret, $operation),
        );
    }

    /**
     * Turn the list fields of a request into the flat lines GetPayIn signs.
     *
     * `items` (a list of `product_id` and `quantity` pairs) becomes `items.N.product_id` then
     * `items.N.quantity` for each entry in list order, and is appended after every other field,
     * which is where version 1 takes it. Any other list, such as `images`, becomes one
     * `name.N` line per entry in place, or a single `name` line with an empty value when the
     * list is empty. A field that is not a list is left as it is.
     *
     * @param array $signed Signed fields; a value may be a list.
     * @return array
     */
    public static function expand_lists(array $signed) {
        $flat  = array();
        $items = array();

        foreach ($signed as $name => $value) {
            if (!is_array($value)) {
                $flat[$name] = $value;
                continue;
            }

            $list = array_values($value);

            if ($name === 'items') {
                foreach ($list as $position => $item) {
                    $items['items.' . $position . '.product_id'] = isset($item['product_id']) ? $item['product_id'] : '';
                    $items['items.' . $position . '.quantity']   = isset($item['quantity']) ? $item['quantity'] : '';
                }
                continue;
            }

            if (empty($list)) {
                $flat[$name] = '';
                continue;
            }

            foreach ($list as $position => $entry) {
                $flat[$name . '.' . $position] = $entry;
            }
        }

        return array_merge($flat, $items);
    }

    /**
     * Put the flat signed lines back into the shape of a JSON body: `images.N` into the list
     * `images` (a lone empty `images` line is the empty list) and `items.N.field` into the list
     * `items` of objects, with the quantity as an integer.
     *
     * @param array $fields         Flat fields as signed.
     * @param array $integer_fields Names whose value is sent as an integer.
     * @return array
     */
    public static function nest_fields(array $fields, array $integer_fields = array()) {
        $nested = array();

        foreach ($fields as $name => $value) {
            $name = (string) $name;

            if (preg_match('/^items\.(\d+)\.(product_id|quantity)$/', $name, $match)) {
                $nested['items'][(int) $match[1]][$match[2]] = $match[2] === 'quantity' ? (int) $value : $value;
                continue;
            }

            if (preg_match('/^images\.(\d+)$/', $name, $match)) {
                $nested['images'][(int) $match[1]] = $value;
                continue;
            }

            if ($name === 'images' && $value === '') {
                $nested['images'] = array();
                continue;
            }

            $nested[$name] = in_array($name, $integer_fields, true) && preg_match('/^-?\d+$/', (string) $value) ? (int) $value : $value;
        }

        return $nested;
    }

    /**
     * The name a flat signed line has in a multipart body: `items.N.field` is sent as
     * `items[N][field]`, every other name as it is.
     *
     * @param string $name Flat field name.
     * @return string
     */
    public static function multipart_name($name) {
        return preg_replace('/^items\.(\d+)\.(product_id|quantity)$/', 'items[$1][$2]', (string) $name);
    }

    /**
     * The signed fields of a received callback, in the order they appear in it.
     *
     * The core four are always signed, so they count as empty when missing. The extras count
     * only when present. Nothing else on the callback is covered by either signature.
     *
     * @param string $context One of CONTEXT_REDIRECT or CONTEXT_WEBHOOK.
     * @param array  $params  Received callback parameters.
     * @return array<string,string>
     */
    public static function callback_fields($context, array $params) {
        $extras = $context === self::CONTEXT_WEBHOOK ? self::WEBHOOK_EXTRA_FIELDS : self::REDIRECT_EXTRA_FIELDS;
        $fields = array();

        foreach (self::CORE_FIELDS as $name) {
            $fields[$name] = array_key_exists($name, $params) ? self::stringify($params[$name]) : '';
        }

        foreach ($params as $name => $value) {
            if (in_array((string) $name, $extras, true)) {
                $fields[(string) $name] = self::stringify($value);
            }
        }

        return $fields;
    }

    /**
     * Whether the fields version 1 joins without a separator have the shape GetPayIn always
     * sends them in. `success` is exactly 0 or 1, `invoice_id` is digits only and
     * `invoice_status` is one of the known statuses, so the signed text names one invoice and
     * one status. The free text
     * after them (`message` and the extras) cannot be pinned, which is why a version 1 callback
     * is trusted for those four values only.
     *
     * @param array $params Received callback parameters.
     * @return bool
     */
    public static function v1_shape_ok(array $params) {
        foreach (array('success', 'invoice_id', 'invoice_status') as $name) {
            if (!isset($params[$name]) || !is_scalar($params[$name])) {
                return false;
            }
        }

        $success = self::stringify($params['success']);
        $status  = self::stringify($params['invoice_status']);

        return ($success === '0' || $success === '1')
            && preg_match('/\A[0-9]+\z/', self::stringify($params['invoice_id'])) === 1
            && in_array($status, self::INVOICE_STATUSES, true);
    }

    /**
     * Whether a received browser return or webhook carries a valid signature.
     *
     * When `signature_v2` is present it must verify, and a bad one is refused even if
     * `signature` would have matched. Version 1 is accepted only when version 2 is absent and the
     * fields it joins have their fixed shape (see {@see v1_shape_ok()}). A
     * webhook's version 2 text also covers its `event`, which version 1 leaves out; a webhook
     * without one cannot verify under version 2.
     *
     * @param string $context One of CONTEXT_REDIRECT or CONTEXT_WEBHOOK.
     * @param array  $params  Received callback parameters.
     * @param string $secret  Hash token.
     * @return bool
     */
    public static function verify_callback($context, array $params, $secret) {
        $secret = (string) $secret;

        if ($secret === '') {
            return false;
        }

        $fields = self::callback_fields($context, $params);

        if (array_key_exists('signature_v2', $params)) {
            $received = $params['signature_v2'];

            if (!is_string($received) || $received === '') {
                return false;
            }

            if ($context === self::CONTEXT_WEBHOOK) {
                if (!isset($params['event']) || !is_string($params['event']) || $params['event'] === '') {
                    return false;
                }
                $fields['event'] = $params['event'];
            }

            return hash_equals(self::v2($context, $fields, $secret), $received);
        }

        $received = isset($params['signature']) && is_string($params['signature']) ? $params['signature'] : '';

        if ($received === '' || !self::v1_shape_ok($params)) {
            return false;
        }

        return hash_equals(self::v1(array_values($fields), $secret), $received);
    }
}
