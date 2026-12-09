<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GlobalSiteSelector\Tests\Unit\Controller;

use OCA\GlobalSiteSelector\AuditLog\Operation;
use OCA\GlobalSiteSelector\ConfigLexicon;
use OCA\GlobalSiteSelector\Controller\MasterController;
use OCA\GlobalSiteSelector\Exceptions\LookupServerConfigurationException;
use OCA\GlobalSiteSelector\GlobalSiteSelector;
use OCA\GlobalSiteSelector\Lookup;
use OCA\GlobalSiteSelector\Service\AuditLogService;
use OCA\GlobalSiteSelector\Service\GlobalScaleService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Services\IAppConfig;
use OCP\Http\Client\IResponse;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Mail\IEmailValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class MasterControllerTest extends TestCase {
	private IUserSession&MockObject $userSession;
	private IGroupManager&MockObject $groupManager;
	private GlobalSiteSelector&MockObject $gss;
	private GlobalScaleService&MockObject $globalScaleService;
	private IConfig&MockObject $config;
	private IAppConfig&MockObject $appConfig;
	private Lookup&MockObject $lookup;
	private AuditLogService&MockObject $auditLogService;
	private IEmailValidator&MockObject $emailValidator;
	private MasterController $controller;

	public function setUp(): void {
		parent::setUp();

		$this->userSession = $this->createMock(IUserSession::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->gss = $this->createMock(GlobalSiteSelector::class);
		$this->globalScaleService = $this->createMock(GlobalScaleService::class);
		$this->config = $this->createMock(IConfig::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->lookup = $this->createMock(Lookup::class);
		$this->auditLogService = $this->createMock(AuditLogService::class);
		$this->emailValidator = $this->createMock(IEmailValidator::class);

		$this->controller = new MasterController(
			'globalsiteselector',
			$this->createMock(IRequest::class),
			$this->createMock(IURLGenerator::class),
			$this->userSession,
			$this->groupManager,
			$this->gss,
			$this->globalScaleService,
			$this->config,
			$this->appConfig,
			$this->lookup,
			$this->auditLogService,
			$this->createMock(LoggerInterface::class),
			$this->emailValidator,
		);
	}

	private function prepareModerator(bool $isModerator, bool $enforceMail = false): void {
		$moderator = $this->createMock(IUser::class);
		$moderator->method('getUID')->willReturn('moderator');
		$this->gss->method('isMaster')->willReturn(true);
		$this->appConfig->method('getAppValueBool')->willReturnCallback(
			fn (string $key): bool => match ($key) {
				ConfigLexicon::ENABLE_PREP_ACCOUNTS => true,
				ConfigLexicon::ENFORCE_PREP_ACCOUNTS_MAIL => $enforceMail,
				default => false,
			}
		);
		$this->userSession->method('getUser')->willReturn($moderator);
		$this->config->method('getSystemValueString')->with('gss.moderators', '')->willReturn('moderators');
		$this->groupManager->method('isInGroup')->with('moderator', 'moderators')->willReturn($isModerator);
		$this->lookup->method('search')->willReturn('');
		$this->lookup->method('getInstances')->willReturn(['Node1.example']);
	}

	private function mockRemoteStatus(int $status): void {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$this->globalScaleService->method('sendToLocation')->willReturn($response);
	}

	public function testPrepAccountWritesAuditLog(): void {
		$this->prepareModerator(true);
		$this->mockRemoteStatus(Http::STATUS_OK);
		$this->auditLogService->expects($this->once())
			->method('log')
			->with(Operation::AccountPrepared, 'Account "%s" prepared on instance %s', [
				'userId' => 'alice',
				'instance' => 'node1.example',
			]);

		$response = $this->controller->prepAccount('alice', 'Node1.example', 'Alice');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testPrepAccountRemoteFailureWritesNoAuditLog(): void {
		$this->prepareModerator(true);
		$this->mockRemoteStatus(Http::STATUS_INTERNAL_SERVER_ERROR);
		$this->auditLogService->expects($this->never())->method('log');

		$response = $this->controller->prepAccount('alice', 'node1.example');

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
	}

	public function testPrepAccountByNonModeratorWritesAuditLog(): void {
		$this->prepareModerator(false);
		$this->globalScaleService->expects($this->never())->method('sendToLocation');
		$this->auditLogService->expects($this->once())
			->method('log')
			->with(Operation::ModeratorAccessDenied, 'Global scale moderator access denied for "%s"', [
				'userId' => 'moderator',
			]);

		$response = $this->controller->prepAccount('alice', 'node1.example');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertTrue($response->isThrottled());
	}

	public function testPrepAccountWithoutSessionAccountWritesNoAuditLog(): void {
		$this->gss->method('isMaster')->willReturn(true);
		$this->appConfig->method('getAppValueBool')->willReturn(true);
		$this->userSession->method('getUser')->willReturn(null);
		$this->auditLogService->expects($this->never())->method('log');

		$response = $this->controller->prepAccount('alice', 'node1.example');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}

	public function testPrepAccountWithDisabledFeatureWritesNoAuditLog(): void {
		$this->gss->method('isMaster')->willReturn(true);
		$this->appConfig->method('getAppValueBool')->willReturn(false);
		$this->auditLogService->expects($this->never())->method('log');

		$response = $this->controller->prepAccount('alice', 'node1.example');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}

	public function testPrepAccountOnUnknownInstanceWritesNoAuditLog(): void {
		$this->prepareModerator(true);
		$this->globalScaleService->expects($this->never())->method('sendToLocation');
		$this->auditLogService->expects($this->never())->method('log');

		$response = $this->controller->prepAccount('alice', 'unknown.example');

		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
	}

	private function expectRemotePayload(array $payload): void {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(Http::STATUS_OK);
		$this->globalScaleService->expects($this->once())->method('sendToLocation')
			->with('post', 'node1.example', '/index.php/apps/globalsiteselector/initaccount', $payload, $this->anything())
			->willReturn($response);
	}

	public function testPrepAccountWithoutEnforcedMailSendsNoEmail(): void {
		$this->prepareModerator(true);
		$this->emailValidator->expects($this->never())->method('isValid');
		$this->lookup->expects($this->never())->method('isEmailKnown');
		$this->expectRemotePayload(['uid' => 'alice', 'displayName' => 'Alice']);

		$response = $this->controller->prepAccount('alice', 'node1.example', 'Alice', 'alice@example.com');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public function testPrepAccountWithEnforcedMailSendsEmail(): void {
		$this->prepareModerator(true, true);
		$this->emailValidator->method('isValid')->with('alice@example.com')->willReturn(true);
		$this->lookup->expects($this->once())->method('isEmailKnown')->with('alice@example.com')->willReturn(false);
		$this->expectRemotePayload(['uid' => 'alice', 'displayName' => 'Alice', 'email' => 'alice@example.com']);

		$response = $this->controller->prepAccount('alice', 'node1.example', 'Alice', ' alice@example.com ');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
	}

	public static function dataPrepAccountWithRejectedEmail(): array {
		return [
			'missing email' => ['', false, false, Http::STATUS_BAD_REQUEST, ['invalid email']],
			'invalid email' => ['alice', false, false, Http::STATUS_BAD_REQUEST, ['invalid email']],
			'known email' => ['alice@example.com', true, true, Http::STATUS_BAD_REQUEST, ['already existing email']],
			'lookup server error' => ['alice@example.com', true, new \RuntimeException('lookup server error'), Http::STATUS_SERVICE_UNAVAILABLE, ['cannot verify email']],
			'no lookup server' => ['alice@example.com', true, new LookupServerConfigurationException(), Http::STATUS_SERVICE_UNAVAILABLE, ['cannot verify email']],
		];
	}

	#[DataProvider('dataPrepAccountWithRejectedEmail')]
	public function testPrepAccountWithRejectedEmail(string $email, bool $isValid, bool|\Exception $isKnown, int $status, array $data): void {
		$this->prepareModerator(true, true);
		$this->emailValidator->method('isValid')->with($email)->willReturn($isValid);
		if ($isKnown instanceof \Exception) {
			$this->lookup->method('isEmailKnown')->willThrowException($isKnown);
		} else {
			$this->lookup->method('isEmailKnown')->willReturn($isKnown);
		}
		$this->globalScaleService->expects($this->never())->method('sendToLocation');
		$this->auditLogService->expects($this->never())->method('log');

		$response = $this->controller->prepAccount('alice', 'node1.example', 'Alice', $email);

		$this->assertSame($status, $response->getStatus());
		$this->assertSame($data, $response->getData());
	}
}
