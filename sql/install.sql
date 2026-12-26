-- 小易AI智能题库 · 数据库结构 + 初始数据 v1.0
-- MySQL 5.7+ / utf8mb4
-- 只含表结构与站点初始配置，不含任何业务数据。
-- 导入后默认管理员：admin / Admin@2026（登录后请立刻改密码）
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS=0;

DROP TABLE IF EXISTS `ai_providers`;
CREATE TABLE `ai_providers` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(60) NOT NULL COMMENT '供应商名称',
  `base_url` varchar(255) NOT NULL COMMENT '接口地址，兼容 OpenAI 格式',
  `api_key` varchar(255) NOT NULL,
  `model` varchar(80) NOT NULL,
  `system_prompt` text COMMENT '留空用内置提示词',
  `timeout` smallint(5) unsigned NOT NULL DEFAULT '30',
  `temperature` decimal(3,2) NOT NULL DEFAULT '0.00',
  `max_tokens` smallint(5) unsigned NOT NULL DEFAULT '64',
  `is_default` tinyint(4) NOT NULL DEFAULT '0' COMMENT '1=默认供应商',
  `status` tinyint(4) NOT NULL DEFAULT '1' COMMENT '1=启用',
  `sort_order` int(11) NOT NULL DEFAULT '0',
  `remark` varchar(200) NOT NULL DEFAULT '',
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_active` (`status`,`is_default`,`sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='AI 供应商';
DROP TABLE IF EXISTS `api_keys`;
CREATE TABLE `api_keys` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `name` varchar(60) NOT NULL,
  `prefix` varchar(16) NOT NULL COMMENT '前 12 位，供人眼识别',
  `key_plain` varchar(64) NOT NULL DEFAULT '' COMMENT '明文密钥',
  `key_hash` char(64) NOT NULL COMMENT 'sha256',
  `status` tinyint(4) NOT NULL DEFAULT '1',
  `policy` varchar(16) NOT NULL DEFAULT 'bank_ai' COMMENT 'bank=纯题库 bank_ai=题库优先+AI ai=纯AI',
  `last_used_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_hash` (`key_hash`),
  KEY `idx_user` (`user_id`),
  KEY `idx_key_plain` (`key_plain`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='API 密钥';
DROP TABLE IF EXISTS `auth_tokens`;
CREATE TABLE `auth_tokens` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `selector` char(24) NOT NULL,
  `validator_hash` char(64) NOT NULL,
  `expires_at` datetime NOT NULL,
  `user_agent` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_used_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_selector` (`selector`),
  KEY `idx_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='自动登录令牌';
DROP TABLE IF EXISTS `cards`;
CREATE TABLE `cards` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(32) NOT NULL,
  `credits` int(11) NOT NULL COMMENT '面额：可兑换次数',
  `batch` varchar(40) DEFAULT NULL COMMENT '生成批次',
  `status` tinyint(4) NOT NULL DEFAULT '0' COMMENT '0=未使用 1=已使用 2=作废',
  `used_by` int(10) unsigned DEFAULT NULL,
  `used_at` datetime DEFAULT NULL,
  `created_by` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_code` (`code`),
  KEY `idx_status` (`status`),
  KEY `idx_batch` (`batch`),
  KEY `idx_used_by` (`used_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='卡密表';
DROP TABLE IF EXISTS `credit_logs`;
CREATE TABLE `credit_logs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `delta` int(11) NOT NULL COMMENT '正=增加 负=消耗',
  `balance` int(11) NOT NULL COMMENT '变动后余额',
  `type` varchar(24) NOT NULL COMMENT 'register/card/ai/admin/refund',
  `ref` varchar(64) DEFAULT NULL,
  `remark` varchar(160) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_user` (`user_id`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='次数流水';
DROP TABLE IF EXISTS `email_codes`;
CREATE TABLE `email_codes` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `email` varchar(120) NOT NULL,
  `code_hash` char(64) NOT NULL,
  `purpose` varchar(20) NOT NULL DEFAULT 'register',
  `attempts` tinyint(4) NOT NULL DEFAULT '0',
  `ip` varchar(45) DEFAULT NULL,
  `expires_at` datetime NOT NULL,
  `used_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_email` (`email`,`purpose`,`created_at`),
  KEY `idx_ip` (`ip`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='邮箱验证码';
DROP TABLE IF EXISTS `invite_records`;
CREATE TABLE `invite_records` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `inviter_id` int(10) unsigned NOT NULL,
  `invitee_id` int(10) unsigned NOT NULL,
  `code` varchar(32) NOT NULL,
  `reward_inviter` int(11) NOT NULL DEFAULT '0',
  `reward_invitee` int(11) NOT NULL DEFAULT '0',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_invitee` (`invitee_id`),
  KEY `idx_inviter` (`inviter_id`),
  KEY `idx_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='邀请关系';
DROP TABLE IF EXISTS `query_logs`;
CREATE TABLE `query_logs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned DEFAULT NULL,
  `key_id` int(10) unsigned DEFAULT NULL,
  `title` varchar(500) DEFAULT NULL,
  `hit_level` varchar(12) DEFAULT NULL COMMENT 'exact/similar/ai/miss',
  `cost` int(11) NOT NULL DEFAULT '0' COMMENT '消耗次数',
  `ms` int(11) NOT NULL DEFAULT '0',
  `ip` varchar(45) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_user` (`user_id`,`id`),
  KEY `idx_level` (`hit_level`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='查询日志';
DROP TABLE IF EXISTS `questions`;
CREATE TABLE `questions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '0=官方题库',
  `title` text NOT NULL COMMENT '原始题干',
  `q_norm` varchar(512) NOT NULL COMMENT '规范化题干（检索用）',
  `q_hash` char(32) NOT NULL COMMENT '规范化题干 md5',
  `qtype` varchar(16) DEFAULT NULL COMMENT 'single/multi/judge/fill',
  `options` text COMMENT '选项 JSON',
  `answer` text COMMENT '答案，多选以 # 连接',
  `source` varchar(24) NOT NULL DEFAULT 'manual' COMMENT 'manual/import/ai',
  `verified` tinyint(4) NOT NULL DEFAULT '0' COMMENT '1=人工校验过',
  `shared` tinyint(4) NOT NULL DEFAULT '1' COMMENT '1=进公共池',
  `hit_count` int(11) NOT NULL DEFAULT '0',
  `course` varchar(64) DEFAULT NULL,
  `status` tinyint(4) NOT NULL DEFAULT '1' COMMENT '1=正常 0=禁用',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_user_hash` (`user_id`,`q_hash`),
  KEY `idx_user` (`user_id`),
  KEY `idx_shared` (`shared`,`status`),
  FULLTEXT KEY `ft_norm` (`q_norm`) /*!50100 WITH PARSER `ngram` */ 
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='题库';
DROP TABLE IF EXISTS `search_logs`;
CREATE TABLE `search_logs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `kind` varchar(8) NOT NULL DEFAULT 'bank' COMMENT 'bank=题库命中 ai=AI作答',
  `hit_level` varchar(12) NOT NULL DEFAULT '' COMMENT 'exact/similar/ai',
  `title` varchar(500) NOT NULL DEFAULT '',
  `answer` text,
  `options` text,
  `qtype` varchar(12) NOT NULL DEFAULT '',
  `tokens_in` int(10) unsigned NOT NULL DEFAULT '0',
  `tokens_out` int(10) unsigned NOT NULL DEFAULT '0',
  `cost` int(11) NOT NULL DEFAULT '0',
  `model` varchar(80) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_user_kind` (`user_id`,`kind`,`id`),
  KEY `idx_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
DROP TABLE IF EXISTS `settings`;
CREATE TABLE `settings` (
  `k` varchar(64) NOT NULL,
  `v` text,
  `updated_at` datetime DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`k`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='系统设置';
DROP TABLE IF EXISTS `users`;
CREATE TABLE `users` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `username` varchar(120) NOT NULL,
  `nickname` varchar(32) DEFAULT NULL,
  `email` varchar(120) DEFAULT NULL,
  `password_hash` varchar(255) NOT NULL,
  `role` tinyint(4) NOT NULL DEFAULT '0' COMMENT '0=普通用户 1=超管',
  `credits` int(11) NOT NULL DEFAULT '0' COMMENT '剩余次数',
  `credits_total` int(11) NOT NULL DEFAULT '0' COMMENT '累计获得次数',
  `status` tinyint(4) NOT NULL DEFAULT '1' COMMENT '1=正常 0=禁用',
  `invite_code` varchar(32) DEFAULT NULL COMMENT '注册时用的邀请码',
  `invited_by` int(10) unsigned NOT NULL DEFAULT '0',
  `invited_code` varchar(32) DEFAULT NULL,
  `ai_share_pref` tinyint(1) DEFAULT NULL COMMENT 'AI题入库偏好: NULL未选 0私人 1公共',
  `last_login_at` datetime DEFAULT NULL,
  `last_login_ip` varchar(45) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_username` (`username`),
  UNIQUE KEY `uk_invite_code` (`invite_code`),
  KEY `idx_invite` (`invite_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='用户表';

SET FOREIGN_KEY_CHECKS=1;

-- ========== 初始设置 ==========
INSERT INTO `settings` (`k`, `v`) VALUES
  ('site_name', '小易AI智能题库'),
  ('site_slogan', '题库命中秒答，未收录的交给 AI'),
  ('site_desc', '面向学习平台的智能答题服务：本地题库优先命中，未收录题目由 AI 实时作答并自动沉淀，越用越准。'),
  ('register_enabled', '1'),
  ('email_reg_enabled', '1'),
  ('email_suffixes', 'qq.com, 163.com, 126.com, yeah.net, gmail.com, outlook.com, hotmail.com, icloud.com, 139.com, 189.cn, sina.com, aliyun.com'),
  ('register_gift', '10'),
  ('purchase_url', ''),
  ('contact_qq', ''),
  ('contact_wechat', ''),
  ('contact_note', ''),
  ('ai_enabled', '1'),
  ('ai_base_url', ''),
  ('ai_api_key', ''),
  ('ai_model', ''),
  ('ai_timeout', '30'),
  ('hit_cost', '1'),
  ('ai_token_unit', '2000'),
  ('search_log_keep', '300'),
  ('api_daily_limit', '1000'),
  ('icp_no', ''),
  ('police_no', ''),
  ('police_url', '')
ON DUPLICATE KEY UPDATE `k` = `k`;

-- ========== 默认管理员（⚠️ 部署后立即登录修改密码！） ==========
INSERT INTO `users` (`username`, `nickname`, `email`, `password_hash`, `role`, `credits`, `credits_total`, `status`)
VALUES ('admin', '管理员', 'admin@xiaoyi.local', '$2y$10$p2iYKQw0MaFosWlIQiJ.uOm9f3rk4michjUVtuNCvAdVohClYTOcu', 1, 0, 0, 1)
ON DUPLICATE KEY UPDATE `role` = 1, `status` = 1;
