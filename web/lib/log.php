<?php
/**
 * The numbers behind the "Statistik" tab: log_to_db.php adds the number of nodes after every parser
 * run, fetch.php shows the smallest and largest number of every week.
 *
 * Two kinds of database, chosen by $dbAccess in config.php:
 * - MySQL/MariaDB: array('host' => ..., 'db' => ..., 'user' => ..., 'pass' => ...) (the web host);
 * - SQLite: array('sqlite' => '/path/stats.sqlite') (the Docker container). bin/parser stats:import fills it
 *   from a phpMyAdmin export of the MySQL table.
 *
 * Plain PHP 7.2 without Composer: the web host loads this file directly.
 */
class log
{
	/** the SQLite table; ts is a Unix time. src/Stats/StatsDatabase creates the same one */
	const SQLITE_SCHEMA = 'CREATE TABLE IF NOT EXISTS log (ID INTEGER PRIMARY KEY AUTOINCREMENT, ts INTEGER NOT NULL, count INTEGER NOT NULL)';

	/** the calendar weeks are those of the old web host, whose MySQL ran on German time */
	const TIMEZONE = 'Europe/Berlin';

	/** @var mysqli|PDO */
	private $_db;

	/**
	 * @param mysqli|PDO $db
	 */
	public function __construct($db)
	{
		$this->_db = $db;
	}

	/**
	 * Whether config.php names a database at all (an empty array switches the statistics off).
	 *
	 * @param mixed $dbAccess
	 */
	public static function isConfigured($dbAccess)
	{
		return is_array($dbAccess)
			&& (isset($dbAccess['sqlite']) || isset($dbAccess['host'], $dbAccess['user'], $dbAccess['pass'], $dbAccess['db']));
	}

	/**
	 * Opens the database of $dbAccess, or returns null (no database configured, or it does not open; the
	 * reason goes to the error log, never to the visitor).
	 *
	 * @param mixed $dbAccess
	 * @return log|null
	 */
	public static function connect($dbAccess)
	{
		if (!self::isConfigured($dbAccess)) {
			return null;
		}

		if (isset($dbAccess['sqlite'])) {
			try {
				$pdo = new PDO('sqlite:' . $dbAccess['sqlite'], null, null, array(
					PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
					PDO::ATTR_TIMEOUT => 10,
				));
				$pdo->exec(self::SQLITE_SCHEMA);
			} catch (Exception $e) {
				error_log('stats: cannot open the SQLite database ' . $dbAccess['sqlite'] . ': ' . $e->getMessage());

				return null;
			}

			return new log($pdo);
		}

		try {
			$db = new mysqli($dbAccess['host'], $dbAccess['user'], $dbAccess['pass'], $dbAccess['db']);
		} catch (Exception $e) {
			error_log('stats: failed to connect to MySQL: (' . $e->getCode() . ') ' . $e->getMessage());

			return null;
		}

		if ($db->connect_errno) {
			error_log('stats: failed to connect to MySQL: (' . $db->connect_errno . ') ' . $db->connect_error);

			return null;
		}

		return new log($db);
	}

	public function add($count)
	{
		if ($this->_db instanceof PDO) {
			$statement = $this->_db->prepare('INSERT INTO log (ts, count) VALUES (?, ?)');
			$statement->execute(array(time(), (int)$count));

			return;
		}

		$query = "INSERT INTO log SET `count` = ".(int)$count;
		$this->_db->query($query);
	}

	/**
	 * One entry per calendar week (Sunday to Saturday, MySQL WEEK() mode 0): the time of its first
	 * count, the smallest and the largest count. Counts up to 5000 are failed runs and left out, and so
	 * is a week whose minimum falls below 75 % of the last one shown (sources that did not answer).
	 *
	 * @return list<array{ts: int, max: string, min: string}>
	 */
	public function get()
	{
		$weeks = $this->_db instanceof PDO ? $this->sqliteWeeks($this->_db) : $this->mysqlWeeks();

		$resultArray = array();
		$lastMin = 0;

		foreach ($weeks as $week) {
			if ($week['min'] > ($lastMin * 0.75)) {
				$resultArray[] = $week;
				$lastMin = $week['min'];
			}
		}

		return $resultArray;
	}

	/**
	 * The query the web host has always run; the weeks follow the time zone of its MySQL server.
	 *
	 * @return list<array{ts: int, max: string, min: string}>
	 */
	private function mysqlWeeks()
	{
		$query = "SELECT
					TS,
					MIN(count) AS daymin,
					MAX(count) AS daymax
				FROM
					`log`
				WHERE
					`count` > 5000
				GROUP BY CONCAT(YEAR(ts), '/', WEEK(ts))
				ORDER BY ts";
		$result = $this->_db->query($query);

		$weeks = array();

		while ($row = mysqli_fetch_assoc($result)) {
			$date = date_create((string)$row['TS']);
			$weeks[] = array(
				'ts' => $date->getTimestamp(),
				'max' => $row['daymax'],
				'min' => $row['daymin'],
			);
		}

		return $weeks;
	}

	/**
	 * The same weeks as the MySQL query, grouped here (SQLite knows no time zones). Checked against the
	 * chart of the old web host: tests/Web/StatsSqliteTest.
	 *
	 * @return list<array{ts: int, max: string, min: string}>
	 */
	private function sqliteWeeks(PDO $pdo)
	{
		$timezone = new DateTimeZone(self::TIMEZONE);
		$local = new DateTime('now', $timezone);
		$groups = array();

		foreach ($pdo->query('SELECT ts, count FROM log WHERE count > 5000 ORDER BY ID', PDO::FETCH_NUM) as $row) {
			$count = (int)$row[1];
			$local->setTimestamp((int)$row[0]);
			list($year, $dayOfYear, $weekday) = explode(' ', $local->format('Y z w'));
			// MySQL WEEK(ts) mode 0: week 1 starts on the first Sunday of the year, the days before it are week 0
			$firstWeekday = (((int)$weekday - (int)$dayOfYear) % 7 + 7) % 7;
			$key = $year . '/' . (intdiv((int)$dayOfYear + $firstWeekday, 7) + ($firstWeekday === 0 ? 1 : 0));

			if (!isset($groups[$key])) {
				// the web host read the German local time back with date_create(): in the hour that repeats
				// when summer time ends, that gives the later of the two; kept so the chart stays the same
				$groups[$key] = array(
					'ts' => date_create($local->format('Y-m-d H:i:s'), $timezone)->getTimestamp(),
					'max' => $count,
					'min' => $count,
				);
			} elseif ($count < $groups[$key]['min']) {
				$groups[$key]['min'] = $count;
			} elseif ($count > $groups[$key]['max']) {
				$groups[$key]['max'] = $count;
			}
		}

		usort($groups, function ($a, $b) {
			return $a['ts'] - $b['ts'];
		});

		$weeks = array();

		foreach ($groups as $group) {
			// as strings, like the rows of mysqli, so that the page gets exactly the same JSON
			$weeks[] = array('ts' => $group['ts'], 'max' => (string)$group['max'], 'min' => (string)$group['min']);
		}

		return $weeks;
	}
}
