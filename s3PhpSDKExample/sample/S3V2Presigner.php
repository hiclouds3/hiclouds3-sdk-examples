<?php

use Aws\Credentials\CredentialsInterface;
use Aws\S3\S3Client;
use Aws\Signature\SignatureInterface;
use Psr\Http\Message\RequestInterface;

/**
 * Amazon S3 Signature V2 for AWS SDK for PHP v3.
 * Ported from aws-sdk-php 2.8.31 Aws\S3\S3Signature.
 * @link https://github.com/aws/aws-sdk-php/blob/2.8.31/src/Aws/S3/S3Signature.php
 */
class S3V2Presigner implements SignatureInterface
{
    /** @var array Query string values that must be signed */
    private $signableQueryString = [
        'acl',
        'cors',
        'delete',
        'lifecycle',
        'location',
        'logging',
        'notification',
        'partNumber',
        'policy',
        'requestPayment',
        'response-cache-control',
        'response-content-disposition',
        'response-content-encoding',
        'response-content-language',
        'response-content-type',
        'response-expires',
        'restore',
        'tagging',
        'torrent',
        'uploadId',
        'uploads',
        'versionId',
        'versioning',
        'versions',
        'website',
    ];

    /** @var array Sorted headers that must be signed */
    private $signableHeaders = ['Content-MD5', 'Content-Type'];

    /** @var string S3 endpoint host, used to find the bucket of virtual-hosted requests */
    private $endpointHost;

    public function __construct($endpointHost)
    {
        $this->endpointHost = strtolower($endpointHost);
        sort($this->signableQueryString);
    }

    public function signRequest(RequestInterface $request, CredentialsInterface $credentials)
    {
        $request = $this->prepareRequest($request);

        // Add the security token header if one is being used by the credentials
        if ($token = $credentials->getSecurityToken()) {
            $request = $request->withHeader('x-amz-security-token', $token);
        }

        $request = $request
            ->withoutHeader('x-amz-date')
            ->withHeader('Date', gmdate(\DateTime::RFC2822));

        $stringToSign = $this->createCanonicalizedString($request);

        return $request->withHeader(
            'Authorization',
            'AWS ' . $credentials->getAccessKeyId() . ':' . $this->signString($stringToSign, $credentials)
        );
    }

    public function presign(
        RequestInterface $request,
        CredentialsInterface $credentials,
        $expires,
        array $options = []
    ) {
        if ($expires instanceof \DateTimeInterface) {
            $expires = $expires->getTimestamp();
        } elseif (!is_numeric($expires)) {
            $expires = strtotime($expires);
        }

        $request = $this->prepareRequest($request);

        // URL encoding already occurs in the URI template expansion. Undo that and encode using the same encoding as
        // GET object, PUT object, etc.
        $uri = $request->getUri();
        $request = $request->withUri($uri->withPath(S3Client::encodeKey(rawurldecode($uri->getPath()))));

        // Make sure to handle temporary credentials
        $query = [];
        if ($token = $credentials->getSecurityToken()) {
            $request = $request->withHeader('x-amz-security-token', $token);
            $query['x-amz-security-token'] = $token;
        }

        // Set query params required for pre-signed URLs
        $query['AWSAccessKeyId'] = $credentials->getAccessKeyId();
        $query['Expires'] = $expires;
        $query['Signature'] = $this->signString(
            $this->createCanonicalizedString($request, $expires),
            $credentials
        );

        // Move X-Amz-* headers to the query string
        foreach (array_keys($request->getHeaders()) as $name) {
            $lowerName = strtolower($name);
            if (strpos($lowerName, 'x-amz-') === 0) {
                $query[$lowerName] = $request->getHeaderLine($name);
                $request = $request->withoutHeader($name);
            }
        }

        $uri = $request->getUri();
        $existing = $uri->getQuery();
        $newQuery = http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        return $request->withUri($uri->withQuery($existing === '' ? $newQuery : $existing . '&' . $newQuery));
    }

    public function signString($string, CredentialsInterface $credentials)
    {
        return base64_encode(hash_hmac('sha1', $string, $credentials->getSecretKey(), true));
    }

    public function createCanonicalizedString(RequestInterface $request, $expires = null)
    {
        $buffer = $request->getMethod() . "\n";

        // Add the interesting headers
        foreach ($this->signableHeaders as $header) {
            $buffer .= $request->getHeaderLine($header) . "\n";
        }

        // Choose dates from left to right based on what's set
        $date = $expires ?: $request->getHeaderLine('date');

        $buffer .= "{$date}\n"
            . $this->createCanonicalizedAmzHeaders($request)
            . $this->createCanonicalizedResource($request);

        return $buffer;
    }

    /**
     * SDK v3 adds headers that are not part of the V2 signature.
     */
    private function prepareRequest(RequestInterface $request)
    {
        return $request
            ->withoutHeader('Authorization')
            ->withoutHeader('x-amz-user-agent');
    }

    private function createCanonicalizedAmzHeaders(RequestInterface $request)
    {
        $headers = [];
        foreach (array_keys($request->getHeaders()) as $name) {
            $lowerName = strtolower($name);
            if (strpos($lowerName, 'x-amz-') === 0) {
                $value = trim($request->getHeaderLine($name));
                if ($value || $value === '0') {
                    $headers[$lowerName] = $lowerName . ':' . $value;
                }
            }
        }

        if (!$headers) {
            return '';
        }

        ksort($headers);

        return implode("\n", $headers) . "\n";
    }

    private function createCanonicalizedResource(RequestInterface $request)
    {
        $bucket = $this->parseBucketName($request);
        // Use the parsed bucket name, or no bucket name when interacting with GetService / path-style requests
        $buffer = $bucket ? "/{$bucket}" : '';
        // Remove encoding from the path and use the S3 specific encoding
        $buffer .= S3Client::encodeKey(rawurldecode($request->getUri()->getPath()));

        // Remove double slashes
        $buffer = str_replace('//', '/', $buffer);
        if ($buffer === '') {
            $buffer = '/';
        }

        // Add sub resource parameters
        $query = $this->parseQuery($request->getUri()->getQuery());
        $first = true;
        foreach ($this->signableQueryString as $key) {
            if (array_key_exists($key, $query)) {
                $value = $query[$key];
                $buffer .= $first ? '?' : '&';
                $first = false;
                $buffer .= $key;
                // Don't add values for empty sub-resources
                if ($value !== '' && $value !== null) {
                    $buffer .= "={$value}";
                }
            }
        }

        return $buffer;
    }

    /**
     * SDK v3 replacement for 2.8's request params: virtual-hosted requests carry the bucket in the host.
     */
    private function parseBucketName(RequestInterface $request)
    {
        $host = strtolower($request->getUri()->getHost());
        $suffix = '.' . $this->endpointHost;

        if ($host !== $this->endpointHost && substr($host, -strlen($suffix)) === $suffix) {
            return substr($host, 0, -strlen($suffix));
        }

        return '';
    }

    private function parseQuery($query)
    {
        $result = [];
        if ($query === '') {
            return $result;
        }
        foreach (explode('&', $query) as $part) {
            $pair = explode('=', $part, 2);
            $result[rawurldecode($pair[0])] = isset($pair[1]) ? rawurldecode($pair[1]) : null;
        }

        return $result;
    }
}
