<?php

/**
 * SPDX-FileCopyrightText: 2017 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GlobalSiteSelector\Tests\Unit;

use OCA\GlobalSiteSelector\Exceptions\LookupServerConfigurationException;
use OCA\GlobalSiteSelector\GlobalSiteSelector;
use OCA\GlobalSiteSelector\Lookup;
use OCP\Federation\ICloudId;
use OCP\Federation\ICloudIdManager;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class LookupTest extends TestCase {
	private MockObject&IClientService $httpClientService;
	private MockObject&Iconfig $config;
	private MockObject&LoggerInterface $logger;
	private MockObject&ICloudIdManager $cloudIdManager;
	private MockObject&GlobalSiteSelector $gss;

	public function setUp(): void {
		parent::setUp();

		$this->httpClientService = $this->createMock(IClientService::class);
		$this->config = $this->createMock(IConfig::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->gss = $this->createMock(GlobalSiteSelector::class);
		$this->cloudIdManager = $this->createMock(ICloudIdManager::class);
	}

	/**
	 * Get Lookup instance
	 */
	private function getInstance(array $mockMethods = []): Lookup&MockObject {
		return $this->getMockBuilder(Lookup::class)
			->setConstructorArgs(
				[
					$this->httpClientService,
					$this->logger,
					$this->cloudIdManager,
					$this->gss,
					$this->config
				]
			)->onlyMethods($mockMethods)->getMock();
	}

	#[DataProvider('dataTestSearch')]
	public function testSearch(string $lookupServerUrl, array $lookupServerResult, string $userLocation, string $expected): void {
		$this->config->method('getSystemValueString')
			->willReturnMap([
				['lookup_server', '', $lookupServerUrl],
				['gss.username_format', '', ''],
			]);

		$lookup = $this->getInstance(['queryLookupServer', 'getUserLocation']);
		$lookup->expects($this->any())->method('queryLookupServer')
			->with('uid')->willReturn($lookupServerResult);
		if (isset($lookupServerResult['federationId'])) {
			$lookup->expects($this->any())->method('getUserLocation')->with($lookupServerResult['federationId'])
				->willReturn($userLocation);
		}

		$userId = 'uid';
		$result = $lookup->search($userId);

		$this->assertSame($expected, $result);
	}

	public function dataTestSearch(): array {
		return [
			['', [], 'location', ''],
			['', ['location' => 'https://nextcloud.com'], 'location', ''],
			['https://lookup.nextcloud.com', ['federationId' => 'user@https://nextcloud.com'], 'https://nextcloud.com', 'https://nextcloud.com'],
			['https://lookup.nextcloud.com', [], 'location', ''],
		];
	}

	private function mockLookupServerSearch(string $expectedSearch, array $expectedKeys, array|string|\Exception $result): void {
		$this->config->method('getSystemValueString')
			->with('gss.username_format', '')->willReturn('sanitize');
		$this->gss->method('getLookupServerUrl')->willReturn('https://lookup.example');

		$client = $this->createMock(IClient::class);
		$get = $client->expects($this->once())->method('get')
			->with('https://lookup.example/users', $this->callback(
				fn (array $options): bool => $options['query']['search'] === urlencode($expectedSearch)
					&& $options['query']['keys'] === $expectedKeys
			));
		if ($result instanceof \Exception) {
			$get->willThrowException($result);
		} else {
			$response = $this->createMock(IResponse::class);
			$response->method('getBody')->willReturn(is_string($result) ? $result : json_encode($result));
			$get->willReturn($response);
		}
		$this->httpClientService->method('newClient')->willReturn($client);
	}

	public function testSearchSanitizesUid(): void {
		$this->mockLookupServerSearch('jose_doe', ['userid'], []);

		$userId = 'josé doe';
		$this->assertSame('', $this->getInstance()->search($userId, true));
	}

	public function testIsEmailKnownDoesNotSanitizeEmail(): void {
		$this->mockLookupServerSearch('alice+gs@example.com', ['email'], ['federationId' => 'alice@node1.example']);

		$this->assertTrue($this->getInstance()->isEmailKnown('alice+gs@example.com'));
	}

	public function testIsEmailKnownWithUnknownEmail(): void {
		$this->mockLookupServerSearch('alice@example.com', ['email'], []);

		$this->assertFalse($this->getInstance()->isEmailKnown('alice@example.com'));
	}

	public function testIsEmailKnownWithoutLookupServer(): void {
		$this->gss->method('getLookupServerUrl')->willThrowException(new LookupServerConfigurationException());

		$this->expectException(LookupServerConfigurationException::class);
		$this->getInstance()->isEmailKnown('alice@example.com');
	}

	public function testIsEmailKnownWithLookupServerError(): void {
		$this->mockLookupServerSearch('alice@example.com', ['email'], new \RuntimeException('lookup server error'));

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('lookup server error');
		$this->getInstance()->isEmailKnown('alice@example.com');
	}

	public function testIsEmailKnownWithInvalidResponse(): void {
		$this->mockLookupServerSearch('alice@example.com', ['email'], 'not json');

		$this->expectException(\UnexpectedValueException::class);
		$this->getInstance()->isEmailKnown('alice@example.com');
	}

	// method is not private anymore
	// maybe rewrite test with different 'gss.username_format'
	//
	//	public function testGetUserLocation() {
	//		$lookup = $this->getInstance();
	//		$cloudId = $this->createMock(ICloudId::class);
	//		$federationId = 'user@nextcloud.com';
	//		$location = 'nextcloud.com';
	//
	//		$cloudId->expects($this->once())->method('getRemote')
	//			->willReturn($location . '/');
	//
	//		$this->cloudIdManager->expects($this->once())->method('resolveCloudId')
	//			->with($federationId)
	//		->willReturn($cloudId);
	//
	//		$result = $this->invokePrivate($lookup, 'getUserLocation', ['user@nextcloud.com']);
	//
	//		$this->assertSame($location, $result);
	//	}
}
