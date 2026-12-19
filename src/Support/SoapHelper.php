<?php
declare(strict_types=1);

namespace MeyiLNET\TurkeyCargo\Support;

use DOMDocument;
use SimpleXMLElement;

final class SoapHelper
{
    public static function escapeXml(string $v): string
    {
        return htmlspecialchars($v, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function buildEnvelope(string $bodyXml): string
    {
        return '<?xml version="1.0" encoding="utf-8"?>'
            . '<soap:Envelope xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"'
            . ' xmlns:xsd="http://www.w3.org/2001/XMLSchema"'
            . ' xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">'
            . '<soap:Body>'
            . $bodyXml
            . '</soap:Body>'
            . '</soap:Envelope>';
    }

    /**
     * Execute a SOAP 1.1 call and parse the XML safely with LIBXML_NONET | LIBXML_NOCDATA.
     *
     * @return array{xml: string, dom: DOMDocument, simpleXml: SimpleXMLElement, status: int}
     */
    public static function call(
        HttpClient $http,
        string $url,
        string $soapAction,
        string $bodyXml,
        string $carrierCode = '',
    ): array {
        $envelope = self::buildEnvelope($bodyXml);
        $headers = [
            'Content-Type' => 'text/xml; charset=utf-8',
        ];
        if ($soapAction !== '') {
            $headers['SOAPAction'] = '"' . trim($soapAction, '"') . '"';
        }

        $response = $http->request('POST', $url, $headers, $envelope);
        $rawXml = trim($response['body']);

        if ($rawXml === '') {
            throw new CarrierException(
                'SOAP servisinden boş yanıt döndü.',
                $carrierCode,
                $response['status'],
                $response['body'],
                HttpClient::redactPayload($envelope),
            );
        }

        $prevUseErrors = libxml_use_internal_errors(true);
        $dom = new DOMDocument('1.0', 'UTF-8');
        $domLoaded = $dom->loadXML($rawXml, LIBXML_NONET | LIBXML_NOCDATA);
        $simpleXml = simplexml_load_string($rawXml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prevUseErrors);

        if (!$domLoaded || !$simpleXml instanceof SimpleXMLElement) {
            throw new CarrierException(
                'SOAP yanıtı geçerli bir XML olarak ayrıştırılamadı (HTTP ' . $response['status'] . ').',
                $carrierCode,
                $response['status'],
                HttpClient::redactPayload($rawXml),
                HttpClient::redactPayload($envelope),
            );
        }

        $faultString = self::findFirstText($simpleXml, 'faultstring');
        if ($faultString !== null && $faultString !== '') {
            throw new CarrierException(
                'SOAP Hatası: ' . $faultString,
                $carrierCode,
                $response['status'],
                HttpClient::redactPayload($rawXml),
                HttpClient::redactPayload($envelope),
            );
        }

        return [
            'xml'       => $rawXml,
            'dom'       => $dom,
            'simpleXml' => $simpleXml,
            'status'    => $response['status'],
        ];
    }

    public static function findFirstText(SimpleXMLElement $root, string $localName): ?string
    {
        $nodes = self::findAllByLocalName($root, $localName);
        if ($nodes === []) {
            return null;
        }

        return trim((string) $nodes[0]);
    }

    /**
     * @return list<SimpleXMLElement>
     */
    public static function findAllByLocalName(SimpleXMLElement $root, string $localName): array
    {
        $safeName = preg_replace('/[^a-zA-Z0-9_.-]/', '', $localName);
        if ($safeName === null || $safeName === '') {
            return [];
        }

        $result = $root->xpath('//*[local-name()="' . $safeName . '"]');
        if (!is_array($result)) {
            return [];
        }

        $list = [];
        foreach ($result as $node) {
            if ($node instanceof SimpleXMLElement) {
                $list[] = $node;
            }
        }

        return $list;
    }
}
