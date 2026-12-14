<?php

/**
 * Class Get
 *
 * This class manages Curl GET request functionality
 *
 * @author    Sven Olaf Oostenbrink <so.oostenbrink@gmail.com>
 * @license   http://opensource.org/licenses/GPL-2.0 GNU Public License, Version 2
 * @copyright Copyright © 2025 Sven Olaf Oostenbrink <so.oostenbrink@gmail.com>
 * @package   Phoundation\Network
 */


declare(strict_types=1);

namespace Phoundation\Network\Curl;

use Exception;
use Phoundation\Accounts\Users\Sessions\Session;
use Phoundation\Cli\CliColor;
use Phoundation\Core\Log\Log;
use Phoundation\Exception\OutOfBoundsException;
use Phoundation\Filesystem\Enums\EnumFileOpenMode;
use Phoundation\Filesystem\PhoDirectory;
use Phoundation\Filesystem\PhoFile;
use Phoundation\Filesystem\PhoRestrictions;
use Phoundation\Network\Curl\Exception\Curl404Exception;
use Phoundation\Network\Curl\Exception\CurlGetException;
use Phoundation\Network\Curl\Exception\CurlNon200Exception;
use Phoundation\Network\Interfaces;
use Phoundation\Utils\Json;
use Phoundation\Utils\Strings;
use Phoundation\Web\Html\Enums\EnumHttpRequestMethod;
use Stringable;
use Throwable;

class Get extends Curl
{
    /**
     * Get class constructor
     *
     * @param Stringable|string|null $_url
     */
    public function __construct(Stringable|string|null $_url = null)
    {
        $this->method          = EnumHttpRequestMethod::get;
        $this->follow_location = true;

        parent::__construct($_url);
    }


    /**
     * Executes the request
     *
     * @return static
     */
    public function execute(): static
    {
        // Use local cache?
        if ($this->cache_timeout) {
            $return = sql()->getColumn('SELECT `data` 
                                        FROM   `network_curl_cache` 
                                        WHERE  `url` = :url 
                                        AND    `created_on` + :cache < NOW()', [
                ':url'   => $this->_url,
                ':cache' => $this->cache_timeout,
            ]);

            if ($return) {
                $this->retry       = 0;
                $this->result_data = Json::decode($return);

                return $this;
            }
        }

        // Prepare the request
        $this->prepare();

        try {
            $data = curl_exec($this->curl);

            // Split data from headers
            if ($data) {
                $this->result_data    = Strings::from($data , "\r\n\r\n");
                $data                 = Strings::until($data, "\r\n\r\n");
                $this->response_headers = explode(PHP_EOL, $data);
            }

            $this->result_status = curl_getinfo($this->curl);

            if (curl_errno($this->curl)) {
                // Oops... cURL request failed!
                throw CurlGetException::new(tr('The cURL request ":url" failed with error ":errno" ":error"', [
                    ':url'   => $this->_url,
                    ':errno' => curl_errno($this->curl),
                    ':error' => curl_error($this->curl),
                ]))
                ->addData([
                    'headers' => $this->response_headers,
                    'data'    => $this->result_data,
                    'info'    => $this->result_status,
                ])
                ->setCode('CURL' . curl_errno($this->curl));
            }

            $this->checkForHttpException();

        } catch (Exception $e) {
            $this->checkForHttpException();
            $this->checkForCurlException($e);

            throw new CurlGetException(tr('Failed to make ":method" request for url ":url"', [
                ':url'    => $this->_url,
                ':method' => $this->method,
            ]), $e);
        }

        // Do we log?
        if ($this->log_directory) {
            // We log!
            Log::notice(ts('cURL result status:'));
            $this->result_status = curl_getinfo($this->curl);

            foreach ($this->result_status as $key => $value) {
                Log::notice(CliColor::apply($key . ' : ', 'white') . Strings::force($value));
            }
        }

        if ($this->get_cookies) {
            // get cookies
            preg_match('/^Set-Cookie:\s*([^;]*)/mi', $this->result_data, $matches);

            if (empty($matches[1])) {
                $this->result_cookies = [];

            } else {
                parse_str($matches[1], $this->result_cookies);
            }
        }

        if ($this->close) {
            // Close this cURL session
            if (!empty($this->cookie_file)) {
                PhoFile::new($this->cookie_file, PhoRestrictions::newWritable(DIRECTORY_DATA . 'curl/'))
                      ->delete();
            }

            unset($this->cookie_file);
        }

        if ($this->cache_timeout) {
            // Store the request results in cache
            unset($this->curl);

            sql()->delete('network_curl_cache', [
                'url' => $this->_url,
            ]);

            sql()->insert('network_curl_cache', [
                'created_by' => Session::getUsersId(),
                'url'        => $this->_url,
                'data'       => Json::encode($this->result_data),
                'headers'    => Json::encode($this->response_headers),
            ]);
        }

        if ($this->save_to_file) {
            file_put_contents($this->save_to_file, $this->result_data);
        }

        $this->retry = 0;

        return $this;
    }


    /**
     * Prepare the cURL request
     *
     * @return void
     */
    protected function prepare(): void
    {
        if (empty($this->_url)) {
            throw new OutOfBoundsException('No URL or existing cURL connection specified');
        }

        // Prepare headers
        if (!$this->request_headers) {
            // Send default headers. Check if we are sending files. If so, use multipart
            if (empty($multipart)) {
                $this->addRequestHeaders([
                    'Accept: text/xml,application/xml,application/xhtml+xml,text/html;q=0.9,text/plain;q=0.8,image/png,*/*;q=0.5',
                    'Cache-Control: max-age=0',
                    'Connection: keep-alive',
                    'Keep-Alive: 300',
                    'Expect:',
                    'Accept-Charset: utf-8,ISO-8859-1;q=0.7,*;q=0.7',
                    'Accept-Language: en-us,en;q=0.5',
                ]);

            } else {
                $this->addRequestHeaders([
                    'Content-Type: multipart/form-data',
                    'boundary={-0-0-0-0-0-(00000000000000000000)-0-0-0-0-0-}',
                    'Accept: text/xml,application/xml,application/xhtml+xml,text/html;q=0.9,text/plain;q=0.8,image/png,*/*;q=0.5',
                    'Cache-Control: max-age=0',
                    'Connection: keep-alive',
                    'Keep-Alive: 300',
                    'Expect:',
                    'Accept-Charset: utf-8,ISO-8859-1;q=0.7,*;q=0.7',
                    'Accept-Language: en-us,en;q=0.5',
                ]);
            }
        }

        // Set general options
        curl_setopt($this->curl, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($this->curl, CURLOPT_URL           , $this->_url);
        curl_setopt($this->curl, CURLOPT_REFERER       , $this->referer);
        curl_setopt($this->curl, CURLOPT_USERAGENT     , $this->getUserAgent());
        curl_setopt($this->curl, CURLOPT_INTERFACE     , Interfaces::getRandomInterfaceIp());
        curl_setopt($this->curl, CURLOPT_TIMEOUT       , $this->timeout);
        curl_setopt($this->curl, CURLOPT_CONNECTTIMEOUT, $this->connect_timeout);
        curl_setopt($this->curl, CURLOPT_SSL_VERIFYHOST, ($this->verify_ssl ? 2 : 0));
        curl_setopt($this->curl, CURLOPT_SSL_VERIFYPEER, $this->verify_ssl);
        curl_setopt($this->curl, CURLOPT_CUSTOMREQUEST , strtoupper($this->method->value));
        curl_setopt($this->curl, CURLOPT_VERBOSE       , $this->verbose);
        curl_setopt($this->curl, CURLOPT_HEADER        , true);
        curl_setopt($this->curl, CURLOPT_FOLLOWLOCATION, ($this->follow_location));
        curl_setopt($this->curl, CURLOPT_MAXREDIRS     , ($this->follow_location ? 50 : null));
        curl_setopt($this->curl, CURLOPT_POST          , false);
        curl_setopt($this->curl, CURLOPT_HTTPHEADER    , $this->request_headers);

        // Log cURL request?
        if ($this->log_directory) {
            curl_setopt($this->curl, CURLOPT_STDERR, PhoFile::new($this->log_directory . getmypid(), $this->log_restrictions)
                                                            ->open(EnumFileOpenMode::writeOnlyAppend)
                                                            ->getStream());
            Log::action(ts('Preparing ":method" cURL request to URL ":url"', [
                ':method' => $this->method,
                ':url'    => $this->_url,
            ]), 2);
        }

        if ($this->user_password) {
            curl_setopt($this->curl, CURLOPT_USERPWD, $this->user_password);
        }

        // Use cookies?
        if (isset_get($this->cookies)) {
            if (!isset_get($this->cookie_file)) {
                $this->cookie_file = PhoFile::newTemporary()
                                            ->getSource();
            }

            // Make sure the specified cookie path exists
            PhoDirectory::new(dirname($this->cookie_file))->ensure();

            // Set cookie options
            curl_setopt($this->curl, CURLOPT_COOKIEJAR    , $this->cookie_file);
            curl_setopt($this->curl, CURLOPT_COOKIEFILE   , $this->cookie_file);
            curl_setopt($this->curl, CURLOPT_COOKIESESSION, true);
        }
//            if ($params['utf8']) {
//                /*
//                 * Set UTF8 transfer header
//                 */
////application/x-www-form-urlencoded
//                $this->result_headers[] = 'Content-Type: application/x-www-form-urlencoded; charset='.$_CONFIG['encoding']['charset'].';';
//                $this->result_headers[] = 'Content-Type: application/x-www-form-urlencoded; charset='.$_CONFIG['encoding']['charset'].';';
//                $this->result_headers[] = 'Content-Type: text/html; charset='.strtolower($_CONFIG['encoding']['charset']).';';
//            }

        // Disable DNS cache?
        if (!$this->dns_cache) {
            curl_setopt($this->curl, CURLOPT_DNS_CACHE_TIMEOUT, 0);
        }

        // Apply other cURL options
        if ($this->options) {
            foreach ($this->options as $key => $value) {
                curl_setopt($this->curl, $key, $value);
            }
        }
    }


    /**
     * Throws an exception for a variety of non 200 HTTP codes
     *
     * @return static
     */
    protected function checkForHttpException(): static
    {
        switch ($this->getHttpCode()) {
            case 200:
                // no break;

            case 304:
                // All is fine!
                return $this;

            case 400:
                $e = new Curl404Exception(tr('Curl got HTTP code "400 - Bad Request" for URL ":url"', [
                    ':url' => $this->_url,
                ]));
                break;

            case 401:
                $e = new Curl404Exception(tr('Curl got HTTP code "401 - Unauthorized" for URL ":url"', [
                    ':url' => $this->_url,
                ]));
                break;

            case 403:
                $e = new Curl404Exception(tr('Curl got HTTP code "403 - Forbidden" for URL ":url"', [
                    ':url' => $this->_url,
                ]));
                break;

            case 404:
                $e = new Curl404Exception(tr('Curl got HTTP code "404 - Not Found" for URL ":url"', [
                    ':url' => $this->_url,
                ]));
                break;

            case 410:
                $e = new Curl404Exception(tr('Curl got HTTP code "410 - Gone" for URL ":url"', [
                    ':url' => $this->_url,
                ]));
                break;

            case 500:
                $e = new Curl404Exception(tr('Curl got HTTP code "500 - Internal Server Errror" for URL ":url"', [
                    ':url' => $this->_url,
                ]));
                break;

            case 503:
                $e = new Curl404Exception(tr('Curl got HTTP code "503 - Service Unavailable" for URL ":url"', [
                    ':url' => $this->_url,
                ]));
                break;

            default:
                $e = new CurlNon200Exception(tr('Curl got HTTP code ":http" for URL ":url"', [
                    ':http' => $this->getHttpCode(),
                    ':url'  => $this->_url,
                ]));
        }

        throw $e->addData([
            'url'             => $this->_url,
            'output'          => $this->result_data,
            'request_headers' => $this->request_headers,
            'result_headers'  => $this->response_headers,
            'result_coookies' => $this->result_cookies,
            'result_status'   => $this->result_status
        ]);
    }


    /**
     * Throws an exception for a variety of cURL error codes
     *
     * @param Throwable $e
     *
     * @return static
     */
    protected function checkForCurlException(Throwable $e): static
    {
        if (++$this->retry <= $this->retries) {
            switch ($e->getCode()) {
                case 'CURL0':
                    // no break;

                case 'CURL28':
                    // For whatever reason, connection gave HTTP code 0 which probably means that the server died
                    // off during connection. This again may mean that the server overloaded. Wait for a few
                    // seconds, and try again for a limited number of times
                    Log::warning(ts('Got HTTP0 for url ":url" at attempt ":retry" with ":connect_timeout" seconds connect timeout', [
                        ':url'             => $this->_url,
                        ':retry'           => $this->retry,
                        ':connect_timeout' => $this->connect_timeout,
                    ]));

                    usleep($this->sleep);

                    return $this->execute();

                case 'CURL92':
                    // This server apparently does not support anything beyond HTTP1.1
                    Log::warning(ts('Got HTTP92 for url ":url" at attempt ":retry", forcing protocol HTTP 1.1 to fix', [
                        ':url'             => $this->_url,
                        ':retry'           => $this->retry,
                        ':connect_timeout' => $this->connect_timeout,
                    ]));

                    $this->http_version = CURL_HTTP_VERSION_1_1;

                    return $this->execute();
            }
        }

        return $this;
    }
}
