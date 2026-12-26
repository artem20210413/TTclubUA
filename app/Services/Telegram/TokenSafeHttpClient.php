<?php

namespace App\Services\Telegram;

use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;
use Telegram\Bot\Exceptions\TelegramSDKException;
use Telegram\Bot\HttpClients\GuzzleHttpClient;

/**
 * Прибирає токен бота з тексту мережевих помилок: cURL додає до нього повну адресу запиту
 * (https://api.telegram.org/bot<токен>/…), а текст помилки йде в лог і чат системних помилок.
 */
class TokenSafeHttpClient extends GuzzleHttpClient
{
    public function send(
        string $url,
        string $method,
        array $headers = [],
        array $options = [],
        bool $isAsyncRequest = false
    ): ResponseInterface|PromiseInterface|null {
        try {
            return parent::send($url, $method, $headers, $options, $isAsyncRequest);
        } catch (TelegramSDKException $e) {
            // Без previous: у вкладеному винятку Guzzle та сама адреса, і лог друкує його теж.
            throw new TelegramSDKException(
                preg_replace('~/bot\d+:[\w-]+~', '/bot***', $e->getMessage()),
                $e->getCode(),
            );
        }
    }
}
