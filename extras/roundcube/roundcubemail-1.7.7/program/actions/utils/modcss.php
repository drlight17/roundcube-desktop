<?php

/*
 +-----------------------------------------------------------------------+
 | This file is part of the Roundcube Webmail client                     |
 |                                                                       |
 | Copyright (C) The Roundcube Dev Team                                  |
 |                                                                       |
 | Licensed under the GNU General Public License version 3 or            |
 | any later version with exceptions for skins & plugins.                |
 | See the README file for a full license statement.                     |
 |                                                                       |
 | PURPOSE:                                                              |
 |   Modify CSS source from a URL                                        |
 +-----------------------------------------------------------------------+
 | Author: Thomas Bruederli <roundcube@gmail.com>                        |
 | Author: Aleksander Machniak <alec@alec.pl>                            |
 +-----------------------------------------------------------------------+
*/

class rcmail_action_utils_modcss extends rcmail_action
{
    private const MAX_SIZE = 5 * 1024 * 1024;

    /**
     * Request handler.
     *
     * @param array $args Arguments from the previous step(s)
     */
    #[\Override]
    public function run($args = [])
    {
        $rcmail = rcmail::get_instance();

        $url = rcube_utils::get_input_string('_u', rcube_utils::INPUT_GET);
        $url = preg_replace('![^a-z0-9.-]!i', '', $url);

        if ($url === null || empty($_SESSION['modcssurls'][$url])) {
            $rcmail->output->sendExitError(403, 'Unauthorized request');
        }

        $realurl = $_SESSION['modcssurls'][$url];

        // don't allow any other connections than http(s)
        if (!preg_match('~^https?://~i', $realurl, $matches)) {
            $rcmail->output->sendExitError(403, 'Invalid URL');
        }

        $cid = rcube_utils::get_input_string('_c', rcube_utils::INPUT_GET);
        $prefix = rcube_utils::get_input_string('_p', rcube_utils::INPUT_GET);

        $container_id = preg_replace('/[^a-z0-9]/i', '', $cid);
        $css_prefix = preg_replace('/[^a-z0-9]/i', '', $prefix);
        $preview = !empty($_GET['_preview']);

        $cacheDir = rtrim((string) $rcmail->config->get('temp_dir', sys_get_temp_dir()), '/\\') . '/modcss-cache';
        $cacheFile = $cacheDir . '/' . sha1($realurl);
        $missFile = $cacheFile . '.miss';

        $source = false;
        $ctype = 'text/css';

        if (is_file($cacheFile)) {
            $cached = @file_get_contents($cacheFile);

            if ($cached !== false && $cached !== '') {
                $source = $cached;
            }
        }

        if ($source === false && !$preview && (!is_file($missFile) || filemtime($missFile) <= time() - 300)) {
            try {
                // Be strict, limit response size and fail fast; a slow external
                // stylesheet must not block the message view.
                $options = [
                    'allow_redirects' => false,
                    'connect_timeout' => 0.8,
                    'timeout' => 1.5,
                    'read_timeout' => 0.8,
                    'stream' => true,
                ];

                $client = rcube::get_instance()->get_http_client($options);
                $response = $client->get($realurl);

                $ctypeHeader = $response->getHeader('Content-Type');
                $ctype = !empty($ctypeHeader) ? $ctypeHeader[0] : '';

                $stream = $response->getBody();
                $fetched = '';
                while (!$stream->eof() && strlen($fetched) < self::MAX_SIZE) {
                    $fetched .= $stream->read(1024);
                }
                $stream->close();

                if (self::is_valid_css($fetched, $ctype)) {
                    $source = $fetched;

                    if (!is_dir($cacheDir)) {
                        @mkdir($cacheDir, 0700, true);
                    }

                    $tmp = $cacheFile . '.' . bin2hex(random_bytes(4));
                    @file_put_contents($tmp, $source, LOCK_EX);
                    @rename($tmp, $cacheFile);
                    @unlink($missFile);
                }
            } catch (\Exception $e) {
                rcube::raise_error($e, true, false);
            }

            if ($source === false) {
                if (!is_dir($cacheDir)) {
                    @mkdir($cacheDir, 0700, true);
                }

                @touch($missFile);
            }
        }

        if ($source !== false) {
            $rcmail->output->sendExit(
                rcube_utils::mod_css_styles($source, $container_id, false, $css_prefix),
                [
                    'Content-Type: text/css',
                    'X-Content-Type-Options: nosniff',
                ]
            );
        }

        // Missing/slow remote CSS: fail open with an empty stylesheet so the
        // message view and tab previews are never blocked.
        $rcmail->output->sendExit('', [
            'Content-Type: text/css',
            'Cache-Control: max-age=60',
            'X-Content-Type-Options: nosniff',
        ]);
    }

    /**
     * Do basic response validation
     */
    private static function is_valid_css(string $source, $ctype): bool
    {
        // Because we can't block all requests to local services we have to be strict
        // on what we proxy to the browser. Here we check if we deal with css or not.

        return preg_match('~^text/(css|plain)~i', (string) $ctype)
            // exclude json and html/xml (ignore leading whitespace and BOM)
            && !preg_match('~^[{<]~', ltrim($source, " \f\n\r\t\v\x00\xFE\xFF\xEF\xBB\xBF"))
            && str_contains($source, '{')
            && str_contains($source, '}')
            && str_contains($source, ':');
    }
}
