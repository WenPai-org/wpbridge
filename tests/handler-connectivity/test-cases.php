<?php
/**
 * Default handler connectivity test cases.
 *
 * @package WPBridge
 */

trait HandlerConnectivityCasesTrait {
	/**
	 * 初始化测试用例
	 */
	private function init_test_cases(): void {
		$this->test_cases = [
			// GitHub Handler - 使用真实项目测试
			'github' => [
				'handler'   => 'GitHubHandler',
				'name'      => 'GitHub Releases',
				'api_url'   => 'https://github.com/developer-developer/developer-developer',
				'test_slug' => 'developer-developer',
				'version'   => '0.0.1',
				'auth'      => '',
				'skip'      => true,
				'skip_reason' => '需要配置真实 GitHub 项目',
			],

			// GitLab Handler
			'gitlab' => [
				'handler'   => 'GitLabHandler',
				'name'      => 'GitLab Releases',
				'api_url'   => 'https://gitlab.com/developer-developer/developer-developer',
				'test_slug' => 'developer-developer',
				'version'   => '1.0.0',
				'auth'      => '',
				'skip'      => true, // 需要真实项目
				'skip_reason' => '需要配置真实 GitLab 项目',
			],

			// Gitee Handler
			'gitee' => [
				'handler'   => 'GiteeHandler',
				'name'      => 'Gitee Releases',
				'api_url'   => 'https://gitee.com/developer-developer/developer-developer',
				'test_slug' => 'developer-developer',
				'version'   => '1.0.0',
				'auth'      => '',
				'skip'      => true,
				'skip_reason' => '需要配置真实 Gitee 项目',
			],

			// WenPai Git Handler
			'wenpai_git' => [
				'handler'   => 'WenPaiGitHandler',
				'name'      => 'WenPai Git',
				'api_url'   => 'https://git.developer.developer/developer-developer/developer-developer',
				'test_slug' => 'developer-developer',
				'version'   => '1.0.0',
				'auth'      => '',
				'skip'      => true,
				'skip_reason' => '需要配置真实 WenPai Git 项目',
			],

			// JSON/PUC Handler
			'json_puc' => [
				'handler'   => 'JsonHandler',
				'name'      => 'JSON/PUC API',
				'api_url'   => 'https://developer.developer/updates/{slug}.json',
				'test_slug' => 'developer-developer',
				'version'   => '1.0.0',
				'auth'      => '',
				'skip'      => true,
				'skip_reason' => '需要配置真实 PUC 端点',
			],

			// AspireCloud Handler
			'aspirecloud' => [
				'handler'   => 'AspireCloudHandler',
				'name'      => 'AspireCloud',
				'api_url'   => 'https://developer.developer',
				'test_slug' => 'developer-developer',
				'version'   => '1.0.0',
				'auth'      => '',
				'skip'      => true,
				'skip_reason' => '需要配置真实 AspireCloud 服务',
			],

			// ArkPress Handler
			'arkpress' => [
				'handler'   => 'ArkPressHandler',
				'name'      => 'ArkPress',
				'api_url'   => 'https://developer.developer',
				'test_slug' => 'developer-developer',
				'version'   => '1.0.0',
				'auth'      => '',
				'skip'      => true,
				'skip_reason' => '需要配置真实 ArkPress 服务',
			],

			// FAIR Handler
			'fair' => [
				'handler'   => 'FairHandler',
				'name'      => 'FAIR Protocol',
				'api_url'   => 'https://developer.developer/fair',
				'test_slug' => 'developer-developer',
				'version'   => '1.0.0',
				'auth'      => '',
				'skip'      => true,
				'skip_reason' => '需要配置真实 FAIR 服务',
			],

			// ZIP Handler
			'zip' => [
				'handler'   => 'ZipHandler',
				'name'      => 'Static ZIP',
				'api_url'   => 'https://developer.developer/plugins/developer-developer.zip',
				'test_slug' => 'developer-developer',
				'version'   => '1.0.0',
				'auth'      => '',
				'skip'      => true,
				'skip_reason' => '需要配置真实 ZIP URL',
			],

			// Bridge Server Handler
			'bridge_server' => [
				'handler'   => 'BridgeServerHandler',
				'name'      => 'Bridge Server',
				'api_url'   => 'http://localhost:8080',
				'test_slug' => 'developer-developer',
				'version'   => '1.0.0',
				'auth'      => '',
				'skip'      => true,
				'skip_reason' => '需要启动本地 Bridge Server',
			],
		];
	}
}
