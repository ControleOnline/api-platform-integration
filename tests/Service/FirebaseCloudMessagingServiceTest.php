<?php

namespace ControleOnline\Tests\Service;

use ControleOnline\Service\FirebaseCloudMessagingService;
use PHPUnit\Framework\TestCase;

class FirebaseCloudMessagingServiceTest extends TestCase
{
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    private function account(string $id): array
    {
        return ['type' => 'service_account', 'client_email' => $id . '@x.iam.gserviceaccount.com', 'private_key' => 'k-' . $id];
    }

    private function fileWith(array $account): string
    {
        $file = tempnam(sys_get_temp_dir(), 'fcm');
        file_put_contents($file, json_encode($account));
        return $this->files[] = $file;
    }

    private function resolve(string $file, string $env): array
    {
        $service = new FirebaseCloudMessagingService('controle-online', $file, sys_get_temp_dir(), $env);
        $method = new \ReflectionMethod($service, 'resolveServiceAccount');

        return $method->invoke($service);
    }

    public function testBase64EnvWinsOverFile(): void
    {
        $env = base64_encode(json_encode($this->account('env')));
        $this->assertSame($this->account('env'), $this->resolve($this->fileWith($this->account('file')), $env));
    }

    public function testRawJsonEnvWinsOverFile(): void
    {
        $env = json_encode($this->account('env'));
        $this->assertSame($this->account('env'), $this->resolve($this->fileWith($this->account('file')), $env));
    }

    public function testFallsBackToFileWhenEnvEmpty(): void
    {
        $this->assertSame($this->account('file'), $this->resolve($this->fileWith($this->account('file')), ''));
    }

    public function testInvalidEnvFallsBackToFile(): void
    {
        $file = $this->fileWith($this->account('file'));
        foreach (['not-base64-or-json!', base64_encode('{"a":1}'), '{"client_email":"a"}', base64_encode('garbage')] as $env) {
            $this->assertSame($this->account('file'), $this->resolve($file, $env));
        }
    }
}
