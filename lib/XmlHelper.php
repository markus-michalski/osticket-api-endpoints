<?php
/**
 * XML Helper Class
 *
 * Provides reusable XML conversion methods for API responses
 *
 * Usage:
 *   try {
 *       $xml = XmlHelper::arrayToXml($data, 'response');
 *       header('Content-Type: application/xml; charset=UTF-8');
 *       echo $xml;
 *   } catch (RuntimeException $e) {
 *       // handle conversion failure (e.g. send an error response)
 *   }
 */
class XmlHelper {

    /**
     * Convert array to XML string
     *
     * Array keys that are not valid XML element names (for example
     * department names with spaces such as "IT Support", or numeric keys)
     * are emitted with a fixed "item" element name and the original key
     * preserved in a "name" attribute. This guarantees well-formed XML for
     * arbitrary key values.
     *
     * @param array $data Data to convert
     * @param string $rootElement Root element name
     * @return string XML string
     * @throws RuntimeException If the data cannot be converted to valid XML
     */
    public static function arrayToXml(array $data, string $rootElement = 'root'): string {
        try {
            $xml = new SimpleXMLElement("<$rootElement/>");
            self::arrayToXmlRecursive($data, $xml);
            $result = $xml->asXML();
        } catch (Throwable $e) {
            error_log('XmlHelper::arrayToXml() failed: ' . $e->getMessage());
            throw new RuntimeException('Failed to convert data to XML', 500, $e);
        }

        if (!is_string($result)) {
            error_log('XmlHelper::arrayToXml() failed: serialization returned no output');
            throw new RuntimeException('Failed to serialize XML output', 500);
        }

        return $result;
    }

    /**
     * Recursive helper for array to XML conversion
     *
     * Handles nested arrays, numeric keys, invalid element names, and null
     * values. Values are escaped to prevent XML injection; keys that are not
     * valid XML element names are carried as a "name" attribute instead.
     *
     * @param array $data Data to convert
     * @param SimpleXMLElement $xml XML element to populate
     * @return void
     */
    private static function arrayToXmlRecursive(array $data, SimpleXMLElement $xml): void {
        foreach ($data as $key => $value) {
            $originalKey = (string)$key;

            // Keys that are not valid XML element names (numeric keys,
            // names with spaces or special characters) use a fixed element
            // name and keep the original key in a "name" attribute.
            if (self::isValidElementName($originalKey)) {
                $elementName = $originalKey;
                $nameAttribute = null;
            } else {
                $elementName = 'item';
                $nameAttribute = $originalKey;
            }

            // Recursive handling for nested arrays
            if (is_array($value)) {
                $subnode = $xml->addChild($elementName);
            } else {
                // Handle null values and escape for XML safety
                $safeValue = $value !== null
                    ? htmlspecialchars((string)$value, ENT_XML1 | ENT_QUOTES, 'UTF-8')
                    : '';
                $subnode = $xml->addChild($elementName, $safeValue);
            }

            // addAttribute() escapes the value itself, so pass the raw key.
            if ($nameAttribute !== null && $subnode instanceof SimpleXMLElement) {
                $subnode->addAttribute('name', $nameAttribute);
            }

            if (is_array($value) && $subnode instanceof SimpleXMLElement) {
                self::arrayToXmlRecursive($value, $subnode);
            }
        }
    }

    /**
     * Whether a string is a valid XML element name
     *
     * Uses a conservative subset of the XML Name production: a name must
     * start with a letter or underscore and may contain letters, digits,
     * hyphens, periods and underscores. Anything else is treated as invalid
     * so it is safely carried as an attribute value instead.
     *
     * @param string $name Candidate element name
     * @return bool
     */
    private static function isValidElementName(string $name): bool {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_.\-]*$/', $name) === 1;
    }
}
