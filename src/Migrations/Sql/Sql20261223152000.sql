CREATE TABLE `rate_limit` (
  `sender_id` varchar(150) NOT NULL,
  `requests_count` int(11) NOT NULL DEFAULT 1,
  `window_start` int(11) NOT NULL,
  PRIMARY KEY (`sender_id`),
  KEY `window_start` (`window_start`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
