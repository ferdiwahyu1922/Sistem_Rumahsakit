<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

class NativeController extends Controller
{
    public function handle(Request $request, string $script): Response
    {
        $nativeDir = base_path('app/Native');
        $nativeFile = $nativeDir . DIRECTORY_SEPARATOR . $script;

        if (!is_file($nativeFile)) {
            abort(404);
        }

        $previousScriptName = $_SERVER['SCRIPT_NAME'] ?? null;
        $previousScriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;

        $_SERVER['SCRIPT_NAME'] = '/' . ltrim($script, '/');
        $_SERVER['SCRIPT_FILENAME'] = $nativeFile;

        $previousCwd = getcwd();
        if ($previousCwd !== false) {
            chdir($nativeDir);
        }

        ob_start();
        try {
            require $nativeFile;
        } catch (\Throwable $e) {
            ob_end_clean();
            if ($previousCwd !== false) {
                chdir($previousCwd);
            }
            if ($previousScriptName === null) {
                unset($_SERVER['SCRIPT_NAME']);
            } else {
                $_SERVER['SCRIPT_NAME'] = $previousScriptName;
            }
            if ($previousScriptFilename === null) {
                unset($_SERVER['SCRIPT_FILENAME']);
            } else {
                $_SERVER['SCRIPT_FILENAME'] = $previousScriptFilename;
            }
            throw $e;
        }

        $content = ob_get_clean();

        $headers = headers_list();
        if (!empty($headers)) {
            header_remove();
        }
        $status = http_response_code() ?: 200;

        if ($previousCwd !== false) {
            chdir($previousCwd);
        }
        if ($previousScriptName === null) {
            unset($_SERVER['SCRIPT_NAME']);
        } else {
            $_SERVER['SCRIPT_NAME'] = $previousScriptName;
        }
        if ($previousScriptFilename === null) {
            unset($_SERVER['SCRIPT_FILENAME']);
        } else {
            $_SERVER['SCRIPT_FILENAME'] = $previousScriptFilename;
        }

        $response = new Response($content, $status);
        foreach ($headers as $headerLine) {
            if (!is_string($headerLine)) {
                continue;
            }
            if (stripos($headerLine, 'HTTP/') === 0) {
                continue;
            }
            $parts = explode(':', $headerLine, 2);
            if (count($parts) !== 2) {
                continue;
            }
            $name = trim($parts[0]);
            $value = trim($parts[1]);
            if ($name === '') {
                continue;
            }
            if (strcasecmp($name, 'Set-Cookie') === 0) {
                $response->headers->set($name, $value, false);
            } else {
                $response->headers->set($name, $value, true);
            }
        }

        return $response;
    }
}
