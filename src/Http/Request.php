<?php
namespace TorrentMonitor\Http;

// Description of a single HTTP request.
final class Request
{
    public string $method = 'GET';
    public string $url;
    /** @var string|array|null POST body: a string (as is) or an array of fields */
    public $body = NULL;
    /** @var string[] headers like "Name: value" */
    public array $headers = array();
    public string $cookie = '';
    public ?string $referer = NULL;
    public bool $follow = FALSE;
    // Page encoding on the site: the response body will be converted from it to UTF-8
    public ?string $charset = NULL;
    // login:password for HTTP Basic
    public ?string $auth = NULL;
    public ?int $timeout = NULL;
    // Tracker name: the proxy is chosen by it; NULL - not a request to a tracker
    public ?string $tracker = NULL;
    // The response is a file, not a page: the Cloudflare solver must not be called for such an address
    public bool $binary = FALSE;
    // Do not bypass Cloudflare and do not use a proxy (requests to torrent clients, notifications)
    public bool $plain = FALSE;
    // The address carries a key (notification services): the log names only the site
    public bool $secret = FALSE;

    private function __construct(string $method, string $url)
    {
        $this->method = $method;
        $this->url = $url;
    }

    public static function get(string $url): self
    {
        return new self('GET', $url);
    }

    /** @param string|array $body */
    public static function post(string $url, $body = ''): self
    {
        $request = new self('POST', $url);
        $request->body = $body;
        return $request;
    }

    public static function json(string $url, $data): self
    {
        $request = self::post($url, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $request->headers[] = 'Content-Type: application/json';
        return $request;
    }

    // POST multipart/form-data. $files: field name => array(file name, contents)
    public static function multipart(string $url, array $fields, array $files = array()): self
    {
        $boundary = '----tm'.bin2hex(random_bytes(12));
        $body = '';
        foreach ($fields as $name => $value)
            $body .= '--'.$boundary."\r\nContent-Disposition: form-data; name=\"".$name."\"\r\n\r\n".$value."\r\n";
        foreach ($files as $name => $file)
            $body .= '--'.$boundary."\r\nContent-Disposition: form-data; name=\"".$name."\"; filename=\""
                .str_replace(array('"', "\r", "\n"), '_', $file[0])."\"\r\nContent-Type: application/octet-stream\r\n\r\n".$file[1]."\r\n";
        $request = self::post($url, $body.'--'.$boundary."--\r\n");
        $request->headers[] = 'Content-Type: multipart/form-data; boundary='.$boundary;
        return $request;
    }

    public function cookie(string $cookie): self { $this->cookie = $cookie; return $this; }
    public function referer(string $referer): self { $this->referer = $referer; return $this; }
    public function header(string $header): self { $this->headers[] = $header; return $this; }
    public function follow(bool $follow = TRUE): self { $this->follow = $follow; return $this; }
    public function charset(?string $charset): self { $this->charset = $charset; return $this; }
    public function auth(string $login, string $password): self { $this->auth = $login.':'.$password; return $this; }
    public function timeout(int $seconds): self { $this->timeout = $seconds; return $this; }
    public function tracker(?string $tracker): self { $this->tracker = $tracker; return $this; }
    public function binary(bool $binary = TRUE): self { $this->binary = $binary; return $this; }
    public function plain(bool $plain = TRUE): self { $this->plain = $plain; return $this; }
    public function secret(bool $secret = TRUE): self { $this->secret = $secret; return $this; }

    public function host(): string
    {
        return strtolower((string)parse_url($this->url, PHP_URL_HOST));
    }

    // scheme://host[:port]
    public function origin(): string
    {
        $parts = parse_url($this->url);
        return (isset($parts['scheme']) ? $parts['scheme'] : 'http').'://'.(isset($parts['host']) ? $parts['host'] : '')
            .(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    // The request that follows this one when the site answers with a redirect to $location.
    // As a browser does: a form sent with POST is not sent again after 301, 302 and 303. Cookies
    // and the password go along only to a host of the same site.
    public function redirected(string $location, int $status): self
    {
        $next = clone $this;
        $next->url = self::resolve($this->url, $location);
        if (($status == 303 && $this->method != 'GET' && $this->method != 'HEAD') || ($status != 307 && $status != 308 && $this->method == 'POST'))
        {
            $next->method = 'GET';
            $next->body = NULL;
            $next->headers = array_values(array_filter($next->headers, function ($h) { return ! preg_match('/^Content-(Type|Length):/i', $h); }));
        }
        if ( ! self::sameSite($this->host(), $next->host()))
        {
            $next->cookie = '';
            $next->auth = NULL;
            $next->headers = array_values(array_filter($next->headers, function ($h) { return ! preg_match('/^(Cookie|Authorization):/i', $h); }));
        }
        return $next;
    }

    // Whether two hosts belong to one site: the same host, with or without www, or one is a part
    // of the other (nnmclub.to and bulk.nnmclub.to). Two hosts that only share an ending are not.
    public static function sameSite(string $a, string $b): bool
    {
        $a = preg_replace('/^www\./', '', strtolower($a));
        $b = preg_replace('/^www\./', '', strtolower($b));
        if ($a === '' || $b === '')
            return FALSE;
        return $a === $b || substr($a, -strlen($b) - 1) === '.'.$b || substr($b, -strlen($a) - 1) === '.'.$a;
    }

    //the address a Location header means when it is met at $base
    public static function resolve(string $base, string $location): string
    {
        $location = preg_replace('/#.*$/s', '', trim($location));
        if (preg_match('~^[a-z][a-z0-9+.\-]*://~i', $location))
            return $location;
        $parts = parse_url($base);
        $scheme = isset($parts['scheme']) ? $parts['scheme'] : 'http';
        $origin = $scheme.'://'.(isset($parts['host']) ? $parts['host'] : '').(isset($parts['port']) ? ':'.$parts['port'] : '');
        $path = isset($parts['path']) && $parts['path'] !== '' ? $parts['path'] : '/';
        if (substr($location, 0, 2) == '//')
            return $scheme.':'.$location;
        if ($location === '')
            return $origin.$path.(isset($parts['query']) ? '?'.$parts['query'] : '');
        if ($location[0] == '/')
            return $origin.$location;
        if ($location[0] == '?')
            return $origin.$path.$location;
        return $origin.substr($path, 0, (int)strrpos($path, '/') + 1).$location;
    }

    public function bodyString(): string
    {
        if (is_array($this->body))
            return http_build_query($this->body);
        return (string)$this->body;
    }
}
