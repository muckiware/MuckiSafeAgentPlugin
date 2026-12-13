<?php declare(strict_types=1);
/**
 * MuckiSafeAgentPlugin
 *
 * @category   SW6 Plugin
 * @package    MuckiSafeAgent
 * @copyright  Copyright (c) 2026 by Muckiware
 * @license    MIT
 * @author     Muckiware
 *
 */
namespace MuckiSafeAgentPlugin\Controller\Admin;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use MuckiSafeAgentPlugin\Core\Defaults as PluginDefaults;
use MuckiSafeAgentPlugin\Service\Action\ActionConfigurationException;
use MuckiSafeAgentPlugin\Service\Hook\HookConfigurationException;
use MuckiSafeAgentPlugin\Service\Setup\ReadModeDowngradeException;
use MuckiSafeAgentPlugin\Service\Setup\SetupException;

/**
 * Shared request/response handling of the setup admin controllers: error
 * body {error, fields?, detail?} ({error, reasons} for conversion_not_possible,
 * 409 {error, repositoryId, sources} for read_mode_downgrade), no-store, strict
 * JSON object payloads.
 * Exceptions of the hook and action configurators (which SetupConfigurator
 * lets through) keep the status codes of RepositoryHookController and
 * ActionController. Request payloads are never logged (they contain host
 * paths); the log only carries the exception message, which holds no payload.
 *
 * Expects a `$logger` property (Psr\Log\LoggerInterface) on the using class.
 */
trait SetupApiResponses
{
    private const INVALID_REQUEST = 'invalid_request';

    private const SETUP_STATUS = [
        self::INVALID_REQUEST => Response::HTTP_BAD_REQUEST,
        SetupException::INVALID_BLUEPRINT => Response::HTTP_UNPROCESSABLE_ENTITY,
        SetupException::INVALID_VALUES => Response::HTTP_UNPROCESSABLE_ENTITY,
        SetupException::SHORT_NAME_TAKEN => Response::HTTP_CONFLICT,
        SetupException::HOOK_CONFLICT => Response::HTTP_CONFLICT,
        SetupException::JOB_RUNNING => Response::HTTP_CONFLICT,
        SetupException::MAINTENANCE_NOT_AVAILABLE => Response::HTTP_UNPROCESSABLE_ENTITY,
        SetupException::AGENT_OUTDATED => Response::HTTP_UNPROCESSABLE_ENTITY,
        SetupException::PREPARE_RUNNING => Response::HTTP_CONFLICT,
        SetupException::AGENT_BUSY => Response::HTTP_CONFLICT,
        SetupException::AGENT_UNAVAILABLE => Response::HTTP_UNPROCESSABLE_ENTITY,
        SetupException::ROLLBACK_ACTIVE => Response::HTTP_CONFLICT,
        SetupException::PREPARE_JOB_NOT_FOUND => Response::HTTP_NOT_FOUND,
        SetupException::SETUP_NOT_FOUND => Response::HTTP_NOT_FOUND,
        SetupException::TEMPLATE_NOT_FOUND => Response::HTTP_NOT_FOUND,
        SetupException::TEMPLATE_READ_ONLY => Response::HTTP_FORBIDDEN,
        SetupException::MISSING_PRIVILEGE => Response::HTTP_FORBIDDEN,
        SetupException::CONVERSION_NOT_POSSIBLE => Response::HTTP_UNPROCESSABLE_ENTITY,
    ];

    private const HOOK_STATUS = [
        HookConfigurationException::INVALID_REQUEST => Response::HTTP_BAD_REQUEST,
        HookConfigurationException::FACILITY_REPOSITORY_NOT_FOUND => Response::HTTP_NOT_FOUND,
        HookConfigurationException::HOOK_NOT_FOUND => Response::HTTP_NOT_FOUND,
        HookConfigurationException::LEGACY_HOOK_CONFLICT => Response::HTTP_CONFLICT,
        HookConfigurationException::FACILITY_UNAVAILABLE => Response::HTTP_SERVICE_UNAVAILABLE,
    ];

    private const ACTION_STATUS = [
        ActionConfigurationException::INVALID_REQUEST => Response::HTTP_BAD_REQUEST,
        ActionConfigurationException::INVALID_DEFINITION => Response::HTTP_UNPROCESSABLE_ENTITY,
        ActionConfigurationException::TECHNICAL_NAME_TAKEN => Response::HTTP_CONFLICT,
        ActionConfigurationException::ACTION_NOT_FOUND => Response::HTTP_NOT_FOUND,
    ];

    /** @param \Closure(): (array<string, mixed>|Response) $operation */
    private function handle(\Closure $operation): Response
    {
        try {
            $result = $operation();

            return $result instanceof Response ? $result : $this->noStore($result);
        } catch (ReadModeDowngradeException $exception) {
            $this->logger->notice($exception->getMessage(), PluginDefaults::DEFAULT_LOGGER_CONFIG);

            return $this->noStore(
                ['error' => ReadModeDowngradeException::CODE, 'repositoryId' => $exception->repositoryId, 'sources' => $exception->sources],
                Response::HTTP_CONFLICT
            );
        } catch (SetupException $exception) {
            return $this->failure($exception, $exception->errorCode, $exception->fields, null, self::SETUP_STATUS[$exception->errorCode] ?? Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (HookConfigurationException $exception) {
            return $this->failure($exception, $exception->errorCode, $exception->fields, null, self::HOOK_STATUS[$exception->errorCode] ?? Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (ActionConfigurationException $exception) {
            return $this->failure($exception, $exception->errorCode, $exception->fields, $exception->detail, self::ACTION_STATUS[$exception->errorCode] ?? Response::HTTP_BAD_REQUEST);
        } catch (\Throwable $exception) {
            $this->logger->error($exception->getMessage(), PluginDefaults::DEFAULT_LOGGER_CONFIG);

            return $this->noStore(['error' => 'operation_failed'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Mapped (expected) failures: client errors are routine (the wizard calls
     * /preview with incomplete values by design) and only logged as notice;
     * a mapped 5xx (Facility unavailable) stays an error.
     *
     * @param list<string> $fields
     */
    private function failure(\Throwable $exception, string $code, array $fields, ?string $detail, int $status): JsonResponse
    {
        if ($status >= Response::HTTP_INTERNAL_SERVER_ERROR) {
            $this->logger->error($exception->getMessage(), PluginDefaults::DEFAULT_LOGGER_CONFIG);
        } else {
            $this->logger->notice($exception->getMessage(), PluginDefaults::DEFAULT_LOGGER_CONFIG);
        }
        $body = ['error' => $code];
        if ($code === SetupException::CONVERSION_NOT_POSSIBLE) {
            // The failed read mode conditions, not field paths.
            $body['reasons'] = $fields;
        } elseif ($fields !== []) {
            $body['fields'] = $fields;
        }
        if ($detail !== null) {
            $body['detail'] = $detail;
        }

        return $this->noStore($body, $status);
    }

    /** @return array<mixed> */
    private function payload(Request $request): array
    {
        try {
            $payload = $request->toArray();
        } catch (\Throwable $exception) {
            throw new SetupException(self::INVALID_REQUEST, 'Invalid request.', [], $exception);
        }
        if (array_is_list($payload) && $payload !== []) {
            throw new SetupException(self::INVALID_REQUEST, 'Invalid request.');
        }

        return $payload;
    }

    /** @param array<string, mixed> $payload */
    private function noStore(array $payload, int $status = Response::HTTP_OK): JsonResponse
    {
        return $this->withNoStore(new JsonResponse($payload, $status));
    }

    /**
     * @template T of Response
     * @param T $response
     * @return T
     */
    private function withNoStore(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->removeCacheControlDirective('private');

        return $response;
    }

    private function download(string $content, string $contentType, string $filename): Response
    {
        $response = new Response($content);
        $response->headers->set('Content-Type', $contentType);
        $response->headers->set('Content-Disposition', 'attachment; filename="' . $filename . '"');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $this->withNoStore($response);
    }
}
