<?php

namespace app\lib\deploy;

use app\lib\DeployInterface;
use Exception;

class kangleadmin implements DeployInterface
{
    private $logger;
    private $url;
    private $path;
    private $username;
    private $skey;
    private $proxy;
    private $cookie;

    public function __construct($config)
    {
        $this->url = rtrim($config['url'], '/');
        if (empty($config['path'])) $config['path'] = '/admin';
        $this->path = rtrim($config['path'], '/');
        $this->username = $config['username'];
        $this->skey = $config['skey'];
        $this->proxy = $config['proxy'] == 1;
    }

    public function check()
    {
        if (empty($this->url) || empty($this->username) || empty($this->skey)) throw new Exception('必填参数不能为空');
        $this->login();
    }

    public function deploy($fullchain, $privatekey, $config, &$info)
    {
        $target = (string)($config['target'] ?? '0');
        if (!in_array($target, ['0', '1'], true)) throw new Exception('部署对象无效');
        if ($target === '1') {
            $this->login();
            $this->deployPanel($fullchain, $privatekey);
            $this->log('EasyPanel面板本身的证书部署成功');
            return;
        }

        $sites = $this->lines($config['name'] ?? '');
        if (!$sites) throw new Exception('网站用户名不能为空');
        $domains = ($config['type'] ?? '0') == '1' ? $this->lines($config['domains'] ?? '') : [null];
        if (!$domains) throw new Exception('没有要部署的域名');
        $multiple = count($sites) > 1;
        if ($multiple && count($sites) * count($domains) > 500) throw new Exception('多网站任务最多支持500个网站与域名组合，请拆分任务');

        $targets = [];
        foreach ($sites as $site) {
            foreach ($domains as $domain) {
                // Keep the existing single-site domain receipt keys for in-flight retries.
                $id = $multiple ? rawurlencode($site).' / '.($domain ?? '账号级SSL') : ($domain ?? $site);
                $targets[$id] = [$site, $domain];
            }
        }
        $activeSite = null;
        \app\lib\DeploymentTargets::run($fullchain, $targets, $info, function ($target) use (&$activeSite, $fullchain, $privatekey) {
            [$site, $domain] = $target;
            if ($activeSite !== $site) {
                $this->login();
                $this->loginVhost($site);
                $activeSite = $site;
            }
            if ($domain === null) $this->deployAccount($fullchain, $privatekey);
            else $this->deployDomain($domain, $fullchain, $privatekey);
            $this->log('网站 '.$site.' '.($domain ?? '账号级SSL').' 证书部署成功');
        }, $config['_checkpoint'] ?? null, $config['_redact_error'] ?? function ($text) use ($privatekey) {
            return \app\lib\SensitiveLog::filter($text, [$this->cookie, $this->skey, $privatekey]);
        });
    }

    private function lines(string $value): array
    {
        $lines = array_map('trim', preg_split('/\R/', $value));
        return array_values(array_unique(array_filter($lines, static fn($line) => $line !== '')));
    }

    private function deployDomain($domain, $fullchain, $privatekey)
    {
        $path = '/vhost/?c=ssl&a=domainSsl';
        $post = [
            'domain' => $domain,
            'certificate' => $fullchain,
            'certificate_key' => $privatekey,
        ];
        $response = http_request($this->url . $path, http_build_query($post), null, $this->cookie, null, $this->proxy);
        if ($response['code'] >= 200 && $response['code'] < 300 && strpos($response['body'], '成功') !== false) {
            return true;
        } elseif (preg_match('/alert\(\'(.*?)\'\)/i', $response['body'], $match)) {
            throw new Exception(htmlspecialchars($match[1]));
        } elseif (strlen($response['body']) > 3 && strlen($response['body']) < 50) {
            throw new Exception(htmlspecialchars($response['body']));
        } else {
            throw new Exception('原因未知(httpCode=' . $response['code'] . ')');
        }
    }

    private function deployAccount($fullchain, $privatekey)
    {
        $path = '/vhost/?c=ssl&a=ssl';
        $post = [
            'certificate' => $fullchain,
            'certificate_key' => $privatekey,
        ];
        $response = http_request($this->url . $path, http_build_query($post), null, $this->cookie, null, $this->proxy);
        if ($response['code'] >= 200 && $response['code'] < 300 && strpos($response['body'], '成功') !== false) {
            return true;
        } elseif (preg_match('/alert\(\'(.*?)\'\)/i', $response['body'], $match)) {
            throw new Exception(htmlspecialchars($match[1]));
        } elseif (strlen($response['body']) > 3 && strlen($response['body']) < 50) {
            throw new Exception(htmlspecialchars($response['body']));
        } else {
            throw new Exception('原因未知(httpCode=' . $response['code'] . ')');
        }
    }

    private function deployPanel($fullchain, $privatekey)
    {
        $path = $this->path . '/index.php?c=security&a=ssl';
        $post = [
            'crt' => $fullchain,
            'key' => $privatekey,
        ];
        $response = http_request($this->url . $path, http_build_query($post), null, $this->cookie, null, $this->proxy);
        if ($response['code'] >= 200 && $response['code'] < 300 && strpos($response['body'], '成功') !== false) {
            return true;
        } elseif (preg_match('/alert\(\'(.*?)\'\)/i', $response['body'], $match)) {
            throw new Exception(htmlspecialchars($match[1]));
        } elseif (strlen($response['body']) > 3 && strlen($response['body']) < 50) {
            throw new Exception(htmlspecialchars($response['body']));
        } else {
            throw new Exception('原因未知(httpCode=' . $response['code'] . ')');
        }
    }

    private function login()
    {
        $url = $this->url . $this->path . '/index.php?c=sso&a=hello&url=' . urlencode($this->url . $this->path . '/index.php?');
        $response = http_request($url, null, null, null, null, $this->proxy);
        if ($response['code'] == 302 && !empty($response['redirect_url'])) {
            $cookie = '';
            if (isset($response['headers']['Set-Cookie'])) {
                foreach ($response['headers']['Set-Cookie'] as $val) {
                    $arr = explode('=', $val);
                    if ($arr[1] == '' || $arr[1] == 'deleted') continue;
                    $cookie .= $val . '; ';
                }
                $query = parse_url($response['redirect_url'], PHP_URL_QUERY);
                parse_str($query, $params);
                if (isset($params['r'])) {
                    $sess_key = $params['r'];
                    $this->login2($cookie, $sess_key);
                    $this->cookie = $cookie;
                    return true;
                } else {
                    throw new Exception('获取SSO凭据失败，sess_key获取失败');
                }
            } else {
                throw new Exception('获取SSO凭据失败，获取cookie失败');
            }
        } elseif (strlen($response['body']) > 3 && strlen($response['body']) < 50) {
            throw new Exception('获取SSO凭据失败 (' . htmlspecialchars($response['body']) . ')');
        } else {
            throw new Exception('获取SSO凭据失败 (httpCode=' . $response['code'] . ')');
        }
    }

    private function login2($cookie, $sess_key)
    {
        $s = md5($sess_key . $this->username . $sess_key . $this->skey);
        $url = $this->url . $this->path . '/index.php?c=sso&a=login&name=' . $this->username . '&r=' . $sess_key . '&s=' . $s;
        $response = http_request($url, null, null, $cookie, null, $this->proxy);
        if ($response['code'] == 302) {
            return true;
        } elseif (strlen($response['body']) > 3 && strlen($response['body']) < 50) {
            throw new Exception('SSO登录失败 (' . htmlspecialchars($response['body']) . ')');
        } else {
            throw new Exception('SSO登录失败 (httpCode=' . $response['code'] . ')');
        }
    }

    private function loginVhost($name)
    {
        $url = $this->url . $this->path . '/index.php?c=vhost&a=impLogin&name=' . rawurlencode($name);
        $response = http_request($url, null, null, $this->cookie, null, $this->proxy);
        if ($response['code'] == 302) {
            http_request($this->url . '/vhost/', null, null, $this->cookie, null, $this->proxy);
        } else {
            throw new Exception('用户面板登录失败 (httpCode=' . $response['code'] . ')');
        }
    }

    public function setLogger($func)
    {
        $this->logger = $func;
    }

    private function log($txt)
    {
        if ($this->logger) {
            call_user_func($this->logger, $txt);
        }
    }
}
