<?php

namespace PaymentGatewayAggregator\API\Controllers;

use PaymentGatewayAggregator\API\ApiResponse;
use PaymentGatewayAggregator\API\Middleware\WooKeyAuthenticator;
use PaymentGatewayAggregator\Core\OutboundSigner;
use PaymentGatewayAggregator\Core\PaymentEvidence;
use PaymentGatewayAggregator\Core\Roles;

if (!defined('ABSPATH')) { exit; }

final class PaymentEvidenceController
{
    public static function permission(string $action): callable
    {
        return static function ($request) use ($action) {
            $query = $request->get_query_params();
            $key = $query['consumer_key'] ?? null;
            $timestamp = $request->get_header('x-pga-archive-time');
            $signature = $request->get_header('x-pga-archive-signature');
            $denied = new \WP_Error('pga_evidence_auth', '付款证据接口认证失败', ['status' => 403]);
            if (!is_ssl() || !is_string($key) || $key === '' || !is_string($query['consumer_secret'] ?? null) || $query['consumer_secret'] === ''
                || $key !== $request->get_param('consumer_key') || $query['consumer_secret'] !== $request->get_param('consumer_secret')
                || !is_string($timestamp) || !preg_match('/^\d{10}$/D', $timestamp) || abs(time() - (int) $timestamp) > 300
                || !is_string($signature) || !preg_match('/^[0-9a-f]{64}$/D', $signature)) {
                return $denied;
            }
            $challenge = implode("\n", ['pga-archive-v1', $action, $timestamp, hash('sha256', $request->get_body()), hash('sha256', $key)]);
            try {
                if (!OutboundSigner::verify($challenge, $signature)) { return $denied; }
            } catch (\Throwable $error) { return $denied; }
            return WooKeyAuthenticator::authenticate($request, WooKeyAuthenticator::LEVEL_CONFIG) && current_user_can(Roles::CAP_MANAGE_GATEWAY_CONFIG)
                ? true : $denied;
        };
    }

    public static function claim(\WP_REST_Request $request)
    {
        $params = $request->get_json_params();
        $limit = $params['limit'] ?? 10;
        if (!is_array($params) || !is_int($limit) || $limit < 1 || $limit > 20) {
            return ApiResponse::error(10005, '证据批次大小须在 1 至 20 之间');
        }
        try {
            $response = ApiResponse::success(['deliveries' => PaymentEvidence::claim($limit)]);
            $response->header('Cache-Control', 'no-store, private');
            return $response;
        } catch (\Throwable $error) {
            return ApiResponse::error(10017, '付款证据暂时无法读取', 503);
        }
    }

    public static function ack(\WP_REST_Request $request)
    {
        $params = $request->get_json_params();
        $ids = $params['delivery_ids'] ?? null;
        if (!is_array($ids) || count($ids) < 1 || count($ids) > 20 || array_values($ids) !== $ids) {
            return ApiResponse::error(10005, '付款证据确认批次无效');
        }
        foreach ($ids as $id) {
            if (!is_string($id) || !preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/D', $id)) {
                return ApiResponse::error(10005, '付款证据确认编号格式错误');
            }
        }
        if (count(array_unique($ids)) !== count($ids)) { return ApiResponse::error(10005, '付款证据确认编号重复'); }
        try {
            return ApiResponse::success(['acknowledged' => PaymentEvidence::acknowledge($ids)]);
        } catch (\UnexpectedValueException $error) {
            return ApiResponse::error(10005, '付款证据未领取或不存在', 409);
        } catch (\Throwable $error) {
            return ApiResponse::error(10017, '付款证据暂时无法确认', 503);
        }
    }
}
