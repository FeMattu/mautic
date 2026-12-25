<?php

declare(strict_types=1);

namespace Mautic\McpBundle\Tests\Functional;

use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\McpBundle\Entity\McpToken;
use Mautic\McpBundle\Security\PersonalTokenFactory;
use Mautic\UserBundle\Entity\Role;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Entity\UserRepository;
use Mautic\UserBundle\Model\RoleModel;
use PHPUnit\Framework\Attributes\DataProvider;

final class McpServerTest extends MauticMysqlTestCase
{
    private const string REDIRECT = 'http://localhost:9999/callback';

    protected function setUp(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        openssl_pkey_export($key, $pem);

        $this->configParams['site_url']                    = 'https://localhost';
        $this->configParams['mcp_enabled']                 = 'testSwitchedOffServerAnswersNobody' !== $this->name();
        $this->configParams['mcp_oauth_private_key']       = $pem;
        $this->configParams['mcp_oauth_encryption_key']    = bin2hex(random_bytes(32));
        $this->configParams['mcp_rate_limit_registration'] = 1000;
        $this->configParams['mcp_rate_limit_token']        = 1000;
        $this->configParams['mcp_rate_limit_failures']     = 1000;

        parent::setUp();
    }

    public function testSwitchedOffServerAnswersNobody(): void
    {
        self::assertSame(503, $this->mcp($this->personalToken(['mcp:read']), 'tools/list')['status']);
    }

    public function testMissingOrUnknownTokenIsRefusedAndPointsToTheMetadata(): void
    {
        self::assertSame(401, $this->mcp('unknown', 'initialize')['status']);
        self::assertStringContainsString('resource_metadata=', (string) $this->client->getResponse()->headers->get('WWW-Authenticate'));
    }

    public function testPersonalTokenReadsContacts(): void
    {
        $lead = (new Lead())->setEmail('anna@example.com');
        $this->em->persist($lead);
        $this->em->flush();

        $result = $this->call($this->personalToken(['mcp:read']), 'search_contacts', ['search' => 'anna@example.com']);

        self::assertStringContainsString('anna@example.com', $result['text']);
        self::assertFalse($result['error']);
    }

    public function testTokenDoesNotOpenAWebSession(): void
    {
        $token = $this->personalToken(['mcp:read']);
        $this->logoutUser();
        $this->client->getCookieJar()->clear();
        self::assertFalse($this->call($token, 'list_segments', [])['error']);

        $this->client->request('GET', '/s/mcp');
        self::assertStringNotContainsString('mcp-token-name', (string) $this->client->getResponse()->getContent());
    }

    public function testLimitedUserSeesOnlyOwnContacts(): void
    {
        $role = (new Role())->setName('Own contacts');
        $this->em->persist($role);
        $user = (new User())->setUsername('own')->setEmail('own@example.com')->setFirstName('Own')->setLastName('Contacts')->setPassword('x')->setRole($role);
        $this->em->persist($user);
        self::getContainer()->get(RoleModel::class)->setRolePermissions($role, ['mcp:access' => ['use'], 'lead:leads' => ['viewown']]);
        $this->em->persist($role);
        $this->em->persist((new Lead())->setEmail('mine@example.com')->setOwner($user));
        $this->em->persist((new Lead())->setEmail('other@example.com'));
        $this->em->flush();

        $result = $this->call($this->personalToken(['mcp:read'], $user), 'search_contacts', ['search' => '']);

        self::assertStringContainsString('mine@example.com', $result['text']);
        self::assertStringNotContainsString('other@example.com', $result['text']);
    }

    public function testScheduledCampaignNeedsTheLivePermission(): void
    {
        $campaign = (new Campaign())->setName('Next week')->setIsPublished(true)->setPublishUp(new \DateTime('+7 days'));
        $this->em->persist($campaign);
        $this->em->flush();

        $result = $this->call($this->personalToken(['mcp:read', 'mcp:write']), 'update_campaign_draft', ['id' => $campaign->getId(), 'name' => 'Changed']);

        self::assertTrue($result['error'], $result['text']);
    }

    public function testReadTokenCannotWrite(): void
    {
        $response = $this->call($this->personalToken(['mcp:read']), 'create_segment', ['name' => 'Refused']);

        self::assertSame(403, $response['status']);
    }

    public function testRevokedAndExpiredTokensAreRefused(): void
    {
        $token  = $this->personalToken(['mcp:read']);
        $entity = $this->em->find(McpToken::class, McpToken::hash($token));
        self::assertInstanceOf(McpToken::class, $entity);
        $this->em->remove($entity);
        $this->em->flush();

        self::assertSame(401, $this->mcp($token, 'initialize')['status']);
        self::assertSame(401, $this->mcp($this->personalToken(['mcp:read'], days: -1), 'initialize')['status']);
    }

    public function testUserWithoutThePermissionCannotUseTheServer(): void
    {
        $role = (new Role())->setName('No assistants');
        $this->em->persist($role);
        $user = (new User())->setUsername('noai')->setEmail('noai@example.com')->setFirstName('No')->setLastName('Ai')->setPassword('x')->setRole($role);
        $this->em->persist($user);
        $this->em->flush();

        $response = $this->call($this->personalToken(['mcp:read'], $user), 'list_segments', []);

        self::assertTrue(200 !== $response['status'] || $response['error']);
    }

    public function testApplicationConnectsWithConsentAndCannotReplayTheCode(): void
    {
        $clientId = $this->register(self::REDIRECT)['client_id'];
        $verifier = bin2hex(random_bytes(32));
        $code     = $this->authorize($clientId, $verifier, ['mcp:write']);
        $exchange = ['grant_type' => 'authorization_code', 'client_id' => $clientId, 'redirect_uri' => self::REDIRECT, 'code' => $code, 'code_verifier' => $verifier];

        $tokens = $this->token($exchange);
        self::assertResponseIsSuccessful();
        $scopes = explode(' ', $tokens['scope'] ?? '');
        self::assertContains('mcp:write', $scopes);
        self::assertNotContains('mcp:emails:publish', $scopes, 'A permission the user did not tick is not granted.');
        self::assertSame(200, $this->mcp($tokens['access_token'], 'initialize')['status']);

        $this->token($exchange);
        self::assertResponseStatusCodeSame(400);

        $this->client->request('POST', '/oauth2/revoke', ['token' => $tokens['refresh_token'], 'client_id' => $clientId]);
        self::assertResponseIsSuccessful();
        self::assertSame(401, $this->mcp($tokens['access_token'], 'initialize')['status'], 'Revoking ends the access token too.');
    }

    #[DataProvider('foreignRedirects')]
    public function testForeignRedirectAddressCannotRegister(string $uri): void
    {
        $this->register($uri);

        self::assertResponseStatusCodeSame(400);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function foreignRedirects(): iterable
    {
        yield 'other host' => ['https://evil.example/callback'];
        yield 'host as prefix' => ['https://claude.ai.evil.example/callback'];
        yield 'host as user name' => ['https://claude.ai@evil.example/callback'];
        yield 'not encrypted' => ['http://claude.ai/callback'];
        yield 'backslash read as a slash by browsers' => ['https://evil.example\\.claude.ai/callback'];
        yield 'script' => ['javascript:alert(1)'];
    }

    public function testAdministratorCreatesServiceClient(): void
    {
        $crawler = $this->client->request('GET', '/s/mcp');
        self::assertResponseIsSuccessful();
        $admin   = self::getContainer()->get(UserRepository::class)->findOneBy(['username' => 'admin']);
        self::assertInstanceOf(User::class, $admin);
        $crawler = $this->client->request('POST', '/s/mcp/client-create', [
            '_token'       => $crawler->filter('input[name="_token"]')->first()->attr('value'),
            'name'         => 'Nightly export',
            'service_user' => (string) $admin->getId(),
            'scopes'       => ['mcp:read'],
        ]);
        self::assertResponseIsSuccessful();
        $shown = $crawler->filter('.alert-warning code')->each(static fn ($node): string => trim($node->text()));
        self::assertCount(2, $shown);
        [$id, $secret] = $shown;

        $tokens = $this->token(['grant_type' => 'client_credentials', 'client_id' => $id, 'client_secret' => $secret, 'scope' => 'mcp:read']);
        self::assertResponseIsSuccessful();
        self::assertFalse($this->call($tokens['access_token'], 'list_segments', [])['error']);

        $this->token(['grant_type' => 'client_credentials', 'client_id' => $id, 'client_secret' => 'wrong', 'scope' => 'mcp:read']);
        self::assertResponseStatusCodeSame(401);
    }

    public function testManagementNeedsTheFormToken(): void
    {
        $this->client->request('POST', '/s/mcp/rotate-keys');

        self::assertResponseStatusCodeSame(400);
    }

    /**
     * @param list<string> $scopes
     */
    private function personalToken(array $scopes, ?User $user = null, int $days = 30): string
    {
        $user ??= self::getContainer()->get(UserRepository::class)->findOneBy(['username' => 'admin']);
        self::assertInstanceOf(User::class, $user);

        return self::getContainer()->get(PersonalTokenFactory::class)->create($user, 'Test', $scopes, $days);
    }

    /**
     * @return array<string, mixed>
     */
    private function register(string $redirect): array
    {
        $this->client->request('POST', '/oauth2/register', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['client_name' => 'Test', 'redirect_uris' => [$redirect]], JSON_THROW_ON_ERROR));

        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<string> $ticked
     */
    private function authorize(string $clientId, string $verifier, array $ticked): string
    {
        $url = '/s/oauth2/authorize?'.http_build_query([
            'response_type'         => 'code',
            'client_id'             => $clientId,
            'redirect_uri'          => self::REDIRECT,
            'code_challenge'        => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'state'                 => 'abc',
            'scope'                 => 'mcp:read mcp:write mcp:emails:publish',
        ]);
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $this->client->followRedirects(false);
        $this->client->request('POST', $url, [
            '_token'   => $crawler->filter('input[name="_token"]')->attr('value'),
            'txn'      => $crawler->filter('input[name="txn"]')->attr('value'),
            'scopes'   => $ticked,
            'decision' => 'approve',
        ]);
        $this->client->followRedirects();
        parse_str((string) parse_url((string) $this->client->getResponse()->headers->get('Location'), PHP_URL_QUERY), $query);
        self::assertSame('abc', $query['state'] ?? null);
        self::assertIsString($query['code'] ?? null);

        return $query['code'];
    }

    /**
     * @param array<string, string> $parameters
     *
     * @return array<string, mixed>
     */
    private function token(array $parameters): array
    {
        $this->client->request('POST', '/oauth2/token', $parameters);

        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array{status: int, text: string, error: bool}
     */
    private function call(string $token, string $tool, array $arguments): array
    {
        $session = $this->mcp($token, 'initialize')['session'];
        $answer  = $this->mcp($token, 'tools/call', ['name' => $tool, 'arguments' => (object) $arguments], $session);

        return ['status' => $answer['status'], 'text' => $answer['body'], 'error' => str_contains($answer['body'], '"isError":true')];
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return array{status: int, body: string, session: ?string}
     */
    private function mcp(string $token, string $method, array $parameters = [], ?string $session = null): array
    {
        if ('initialize' === $method) {
            $parameters = ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1']];
        }
        $server = ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream'];
        if (null !== $session) {
            $server['HTTP_MCP_SESSION_ID'] = $session;
        }
        $this->client->request('POST', '/mcp', server: $server, content: json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $parameters], JSON_THROW_ON_ERROR));
        $response = $this->client->getResponse();

        return ['status' => $response->getStatusCode(), 'body' => (string) $response->getContent(), 'session' => $response->headers->get('Mcp-Session-Id')];
    }
}
