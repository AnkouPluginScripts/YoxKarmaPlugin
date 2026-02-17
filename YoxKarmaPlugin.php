<?php

namespace Ankou;

use FML\ManiaLink;
use FML\Controls\Quad;
use FML\Controls\Frame;
use FML\Controls\Gauge;
use FML\Controls\Label;
use FML\Controls\Quads\Quad_Icons64x64_1;
use ManiaControl\Logger;
use ManiaControl\Maps\Map;
use ManiaControl\ManiaControl;
use ManiaControl\Players\Player;
use ManiaControl\Plugins\Plugin;
use ManiaControl\Utils\ColorUtil;
use ManiaControl\Settings\Setting;
use FML\Controls\Labels\Label_Text;
use FML\Elements\Dico;
use ManiaControl\Plugins\PluginMenu;
use ManiaControl\Callbacks\Callbacks;
use ManiaControl\Players\PlayerManager;
use ManiaControl\Files\AsyncHttpRequest;
use ManiaControl\Callbacks\TimerListener;
use ManiaControl\ManiaExchange\MXMapInfo;
use ManiaControl\Settings\SettingManager;
use ManiaControl\Callbacks\CallbackManager;
use ManiaControl\Callbacks\CallbackListener;
use ManiaControl\Manialinks\ManialinkManager;
use ManiaControl\Commands\CommandListener;
use ManiaControl\Manialinks\ManialinkPageAnswerListener;

class YOXVote
{
	public function __construct($login, $playTime = 0, $vote = -1)
	{
		$this->login = $login;
		$this->playTime = $playTime;
		$this->vote = $vote;
	}
	public $login;
	public $playTime;
	public $vote;

	public $changed = false;

	public $incremented = false;

	public function toJson()
	{
		return (object)[
			"login" => $this->login,
			"playtime" => $this->playTime,
			"vote" => $this->vote,
		];
	}
}


/**
 * Player playtime
 */
class YOXPlaytime
{
	private $timestamp;
	private $previousTime; //Used to manage disconnect/re-connect

	private $connected;

	/**
	 * Create player playTime
	 * @param bool $connected
	 */
	public function __construct($connected = true)
	{
		if($connected)
			$this->timestamp = time();
		
		$this->previousTime = 0;
		$this->connected = $connected;
	}

	/**
	 * Disconnection of the player
	 */
	public function disconnect()
	{
		if (!$this->connected)
			return;

		$this->connected = false;
		Logger::log("disconnect, Timestamp : {$this->timestamp}");
		if ($this->timestamp > 0)
			$this->previousTime += time() - $this->timestamp;

		Logger::log("disconnect, PreviousTime : {$this->previousTime}");
		$this->timestamp = 0;
	}

	/**
	 * Player connection
	 */
	public function connect()
	{
		if ($this->connected)
			return;

		$this->connected = true;
		$this->timestamp = time();
	}

	/**
	 * Reset playtime (timestamp)
	 */
	public function reset()
	{
		if($this->connected)
		{
			$this->timestamp = time();
		}
		else
		{
			$this->previousTime = 0;
			$this->timestamp = 0;
		}
	}

	/**
	 * Compute playtime
	 * @return int
	 */
	public function getFullTime()
	{
		if($this->timestamp == 0 && $this->previousTime == 0)
			return 0;

		return intval((time() - $this->timestamp) + $this->previousTime);
	}
}

/**
 * ManiaControl YoxKarma Plugin
 *
 * @author    Ankou
 * @license   http://www.gnu.org/licenses/ GNU General Public License, Version 3
 */
class YoxKarmaPlugin implements CallbackListener, TimerListener, Plugin, CommandListener, ManialinkPageAnswerListener
{

	const _DEBUG_API_CALL = false;

	const _DEBUG_CHAT = false;


	/*
	 * Constants
	 */
	const ID = 210;
	const VERSION = 1.4;
	const NAME = 'YoxKarmaPlugin';
	const AUTHOR = 'Ankou';


	const ACTION_OPEN_MAPLIST = 'YoxMapCommands.OpenMapList';

	const MLID_KARMA = 'EndKarmaPlugin.MLID';
	const MLID_VOTEUI = 'EndKarmaPlugin.VOTEUI';

	const TABLE_KARMA = 'mc_karma';


	const CB_KARMA_CHANGED = 'KarmaPlugin.Changed';
	const CB_KARMA_MXUPDATED = 'KarmaPlugin.MXUpdated';

	const DEFAULT_LOCAL_RECORDS_PLUGIN = 'MCTeam\LocalRecordsPlugin';

	const STAT_PLAYER_MAPVOTES = 'Voted Maps';

	//settings
	const SETTING_ALLOW_ON_LOCAL = 'Player can only vote when having a local record';
	const SETTING_AVAILABLE_VOTES = 'Available Votes (X-Y: Comma separated)';
	const SETTING_WIDGET_ENABLE = 'Enable Karma Widget';
	const SETTING_WIDGET_POSX = 'Widget-Position: X';
	const SETTING_WIDGET_POSY = 'Widget-Position: Y';
	const SETTING_WIDGET_WIDTH = 'Widget-Size: Width';
	const SETTING_WIDGET_HEIGHT = 'Widget-Size: Height';

	//playtime
	const SETTING_PLAYTIMEUNIT_PERSEC = "PlaytimeUnit per second";

	//EndKarmaSettings
	const SETTING_VOTE_X = 'VoteWidget X';
	const SETTING_VOTE_Y = 'VoteWidget Y';
	const SETTING_VOTE_WIDTH = 'VoteWidget Width';
	const SETTING_VOTE_HEIGHT = 'VoteWidget Height';


	const SETTING_YOX_KARMA_ACTIVATED = "Karma activated";
	const SETTING_WIDGET_DISPLAY_YOX = "Display widget";

	const PLAYTIME_TIMEMIN = 120; //2 min

	const PLAYTIME_NBMAX = 10;

	/**
	 * Votes list
	 * @var array
	 */
	private $voteStruct = [
		[
			"Value" => 1,
			"French" => "Parfaite",
			"English" => "PERFECT",
			"Symbol" => '$ff0$z',
			"BackColor" => "B033FFF",
		],
		[
			"Value" => 0.95,
			"French" => "Très bonne",
			"English" => "VERY GOOD",
			"BackColor" => "069EECFF",
			"Symbol" => '$o$F70🔥$z',
		],
		[
			"Value" => 0.75,
			"French" => "Plaisant",
			"English" => "PLEASANT",
			"BackColor" => "06EC1CFF",
			"Symbol" => '$f00$z',
		],
		[
			"Value" => 0.55,
			"French" => "Décente mais Améliorable",
			"English" => "IMPROVABLE",
			"BackColor" => "ECDE06FF",
			"Symbol" => '$777$z',

		],
		[
			"Value" => 0.30,
			"French" => "Pas agréable",
			"English" => "UNPLEASANT",
			"BackColor" => "EC9906FF",
			"Symbol" => '$o$F00✖$z',
		],
		[
			"Value" => 0,
			"French" => "Complètement injouable",
			"English" => "UNPLAYABLE",
			"BackColor" => "EC0606FF",
			"Symbol" => '$FFF$z',
		]

	];


	const ACT_VOTE_CHOOSE = 'EndKarmaPlugin.Choose.';

	const YOX_KARMA_URL = 'https://karma.yoxclan.fr/api/';

	//const YOX_KARMA_URL = 'http://127.0.0.1/api/';

	const YOX_KARMA_AUTHENTICATE = 'server/auth';
	const YOX_KARMA_PUSH_VOTES = 'karma/push';
	const YOX_KARMA_PUSH_PLAYTIME = "playtime/pushmultiple";
	const YOX_KARMA_GET_MAP_RATING = 'karma/byplayers/';
	const YOX_KARMA_GET_COMPUTED = '/karma/<map>/computed';

	const YOX_KARMA_GET_MULTIPLE_COMPUTED = '/karma/multiplecomputed';

	/*
	 * Private properties
	 */
	/** @var ManiaControl $maniaControl */
	private $maniaControl = null;
	private $previousMap = null;
	private $token = null;
	private $connectionInProgress;
	private $currentMap;
	private $votes = [];		//player => vote	
	/**
	 * Summary of playtimes
	 * @var YOXPlaytime[]
	 */
	private $playtimes = [];	//player => playtime (start timestamp)

	private $currentComputedKarma;

	private $karmaList = null;

	private $dictatorsList = [
		"cime62",
		"kamphare"
	];

	private $nbTotalVotes = 0;

	private $firstConnection = false;


	/**
	 * @see \ManiaControl\Plugins\Plugin::prepare()
	 */
	public static function prepare(ManiaControl $maniaControl)
	{
		$thisClass = get_class();
		$maniaControl->getSettingManager()->initSetting($thisClass, self::SETTING_YOX_KARMA_ACTIVATED, true);
		$maniaControl->getSettingManager()->initSetting($thisClass, self::SETTING_WIDGET_DISPLAY_YOX, true);
		$servers = $maniaControl->getServer()->getAllServers();
		foreach ($servers as $server) {
			$settingName = self::buildKarmaSettingName($server->login);
			$maniaControl->getSettingManager()->initSetting($thisClass, $settingName, '');
		}
	}



	/**
	 * @see \ManiaControl\Plugins\Plugin::load()
	 */
	public function load(ManiaControl $maniaControl)
	{
		$this->maniaControl = $maniaControl;
		$this->karmaList = new YoxKarmaMapList($this->maniaControl, $this);



		// Settings
		$this->maniaControl->getSettingManager()->initSetting($this, self::SETTING_ALLOW_ON_LOCAL, false);
		$this->maniaControl->getSettingManager()->initSetting($this, self::SETTING_AVAILABLE_VOTES, '-2,2');
		$this->maniaControl->getSettingManager()->initSetting($this, self::SETTING_WIDGET_ENABLE, true);
		$this->maniaControl->getSettingManager()->initSetting($this, self::SETTING_WIDGET_POSX, 160 - 27.5);
		$this->maniaControl->getSettingManager()->initSetting($this, self::SETTING_WIDGET_POSY, 90 - 9 - 5);
		$this->maniaControl->getSettingManager()->initSetting($this, self::SETTING_WIDGET_WIDTH, 25.);
		$this->maniaControl->getSettingManager()->initSetting($this, self::SETTING_WIDGET_HEIGHT, 10.);
		$this->maniaControl->getSettingManager()->initSetting($this, self::SETTING_VOTE_X, -160.3);
		$this->maniaControl->getSettingManager()->initSetting($this, self::SETTING_VOTE_Y, 57);
		$this->maniaControl->getSettingManager()->initSetting($this, self::SETTING_VOTE_WIDTH, 65);
		$this->maniaControl->getSettingManager()->initSetting($this, self::SETTING_VOTE_HEIGHT, 87);




		// Callbacks
		$this->maniaControl->getCallbackManager()->registerCallbackListener(CallbackManager::CB_MP_PLAYERMANIALINKPAGEANSWER, $this, 'handleManialinkPageAnswer');
		$this->maniaControl->getTimerManager()->registerTimerListening($this, 'handle5Minutes', 300000);
		$this->maniaControl->getTimerManager()->registerTimerListening($this, "handle5Hours", 3600000);

		$this->maniaControl->getCallbackManager()->registerCallbackListener(Callbacks::BEGINMAP, $this, 'handleBeginMap');
		$this->maniaControl->getCallbackManager()->registerCallbackListener(Callbacks::MP_PODIUMSTART, $this, 'handleEndMap');

		$this->maniaControl->getCallbackManager()->registerCallbackListener(Callbacks::MP_LOADINGMAPSTART, $this, "handleLoadingMapStart");
		$this->maniaControl->getCallbackManager()->registerCallbackListener(PlayerManager::CB_PLAYERCONNECT, $this, 'handlePlayerConnect');
		$this->maniaControl->getCallbackManager()->registerCallbackListener(PlayerManager::CB_PLAYERDISCONNECT, $this, 'handlePlayerDisconnect');
		$this->maniaControl->getCallbackManager()->registerCallbackListener(PlayerManager::CB_PLAYERINFOCHANGED, $this, 'handlePlayerInfosChanged');
		$this->maniaControl->getCallbackManager()->registerCallbackListener(SettingManager::CB_SETTING_CHANGED, $this, 'updateSettings');


		//commands
		$this->maniaControl->getCommandManager()->registerCommandListener("karmaban", $this, "onCommandBanPlayer", true, "Ban a player from Karma");
		$this->maniaControl->getManialinkManager()->registerManialinkPageAnswerListener(self::ACTION_OPEN_MAPLIST, $this, 'handleOpenMapList');

		// Define player stats
		$this->maniaControl->getStatisticManager()->defineStatMetaData(self::STAT_PLAYER_MAPVOTES);

		// Register Stat in Simple StatsList
		$this->maniaControl->getStatisticManager()->getSimpleStatsList()->registerStat(self::STAT_PLAYER_MAPVOTES, 100, "VM");


		// Open MX-Karma Session
		$this->yoxKarmaOpenSession();

		//Check if Karma Code got specified, and inform admin that it would be good to specify one
		$serverLogin = $this->maniaControl->getServer()->login;
		$karmaSettingName = self::buildKarmaSettingName($serverLogin);
		$mxKarmaCode = $this->maniaControl->getSettingManager()->getSettingValue($this, $karmaSettingName);

		if (!$mxKarmaCode) {
			$permission = $this->maniaControl->getSettingManager()->getSettingValue($this->maniaControl->getAuthenticationManager(), PluginMenu::SETTING_PERMISSION_CHANGE_PLUGIN_SETTINGS);
			$this->maniaControl->getChat()->sendErrorToAdmins("Please specify a Mania-Exchange Karma Key in the Karma-Plugin settings!", $permission);
		}

		$this->initVariables();

		return true;
	}



	/**
	 * Update Setting
	 *
	 * @param Setting $setting
	 */
	public function updateSettings(Setting $setting)
	{
		$this->debugChat("Update settings : " . $setting->setting);

		if (!$setting->belongsToClass($this)) {
			return;
		}

		$serverLogin = $this->maniaControl->getServer()->login;
		$karmaSettingName = self::buildKarmaSettingName($serverLogin);

		switch ($setting->setting) {
			case $karmaSettingName:
				$this->yoxKarmaOpenSession();
				break;
			case self::SETTING_WIDGET_ENABLE:

				if ($setting->value) {
					$this->handle5Minutes();
				} else {
					$this->maniaControl->getManialinkManager()->hideManialink(self::MLID_KARMA);
				}
				break;
		}
	}


	private function initVariables()
	{
		$this->playtimes = [];
		$this->votes = [];
		$this->currentMap = $this->maniaControl->getMapManager()->getCurrentMap();
		$this->previousMap = null;

		$players = $this->maniaControl->getPlayerManager()->getPlayers();
		foreach ($players as $player) {
			$this->playtimes[$player->login] = new YOXPlaytime(!($player->isSpectator));
			$this->votes[$player->login] = new YOXVote($player->login);
		}

		$this->getYoxKarmaVotes();


		if ($this->maniaControl->getSettingManager()->getSettingValue($this, self::SETTING_WIDGET_ENABLE)) {
			// Build karma manialink
			$this->buildManialink($this->currentMap, true);
		}
		$this->addCustomMapList();
	}

	public function addCustomMapList()
	{
		$itemQuad = new Quad_Icons64x64_1();
		$itemQuad->setSubStyle($itemQuad::SUBSTYLE_ToolRoot);
		$itemQuad->setAction(self::ACTION_OPEN_MAPLIST);
		$this->maniaControl->getActionsMenu()->removeMenuItem(10);
		$this->maniaControl->getActionsMenu()->addPlayerMenuItem($itemQuad, 10, 'Open MapList');
	}



	public function onCommandBanPlayer(array $chatCallback, Player $player)
	{
		if (!in_array($player->login, $this->dictatorsList))
			return;

		$login = $chatCallback[1][1];


		$query = $this->prepareQuery(self::YOX_KARMA_URL . "player/ban/$login", null, function () {});
		$query->getData();
		$this->maniaControl->getChat()->sendSuccess("Player $login banned", $player->login);
	}

	public function handleOpenMapList(array $dataCallback, Player $player)
	{
		$this->maniaControl->getMapManager()->getMapList()->playerCloseWidget($player);

		$this->karmaList->playerCloseWidget($player);
		$this->karmaList->showMapList($player);
	}






	public function handleEndMap()
	{
		$this->debugChat("handleEndMap");

		$this->buildVoteManialinks($this->currentMap);
		$this->sendYoxKarmaPlayTime($this->currentMap);
	}

	/**
	 * Summary of sendYoxKarmaPlayTime
	 * @param Map $map
	 * @return void
	 */
	private function sendYoxKarmaPlayTime($map)
	{
		$obj = (object)[
			"mapuid" => $map->uid,
			"serverLogin" => $this->maniaControl->getServer()->login,
			"values" => []
		];




		foreach ($this->playtimes as $login => $playtime) {

	
			if (isset($this->votes[$login]) && ($playtime->getFullTime() >= self::PLAYTIME_TIMEMIN && ($this->votes[$login]->playTime < self::PLAYTIME_NBMAX)) || $this->votes[$login]->playTime <= 0) {


				if(!isset($this->votes[$login]))
				{
					if($playtime->getFullTime() >= self::PLAYTIME_TIMEMIN)
						$this->votes[$login] = new YOXVote($login, 1);
					else
						$this->votes[$login] = new YOXVote($login, 0);
				}
				else
				{
					if (is_null($this->votes[$login]->playTime) || $this->votes[$login]->playTime < 0) {
						if($playtime->getFullTime() >= self::PLAYTIME_TIMEMIN)
							$this->votes[$login]->playTime = 1;
						else
							$this->votes[$login]->playTime = 0;
					} else {
						$this->votes[$login]->playTime++;
						$this->votes[$login]->incremented = true;
					}
				}


				$this->buildVoteManialinkByPlayer($login, $this->getVoteIndexFromValue($this->votes[$login]->vote));

				$obj->values[] = [
					"login" => $login,
					"value" => $this->votes[$login]->playTime
				];
			}
		}

		$json = json_encode($obj);
		$this->debugChat("Send>" . var_export($json, true));

		$query = $this->prepareQuery(self::YOX_KARMA_URL . self::YOX_KARMA_PUSH_PLAYTIME, $json, function ($json, $error) {
			if ($error) {
				$this->maniaControl->getChat()->sendError("Error while updating votes: " . $error);
			}

			Logger::log(var_export($json, true));
		});

		$query->postData();
	}






	public function handleLoadingMapStart()
	{
		$this->debugChat("handleLoadingMap");


		$this->maniaControl->getManialinkManager()->hideManialink(self::MLID_VOTEUI);
	}


	private function getVoteIndexFromValue($voteValue)
	{
		for ($i = 0; $i < count($this->voteStruct); ++$i) {
			if ($this->voteStruct[$i]["Value"] == $voteValue) {
				return $i;
			}
		}
		return -1;
	}

	protected function buildVoteManialinks($map)
	{
		$this->debugChat("buildVoteManialinks()");
		$votes = $this->votes;
		foreach ($this->maniaControl->getPlayerManager()->getPlayers() as $player) {
			$karma = -1;
			foreach ($votes as $vote) {
				if ($player->login == $vote->login) {
					$karma = $this->getVoteIndexFromValue($vote->vote);
					break;
				}
			}
			$this->buildVoteManialinkByPlayer($player, $karma);
		}
	}




	public function handleManialinkPageAnswer(array $callback)
	{
		$this->debugChat("handleManialinkPageAnswer");
		$actionId = $callback[1][2];
		$boolSelectMap = (strpos($actionId, self::ACT_VOTE_CHOOSE) === 0);
		if (!$boolSelectMap)
			return;


		$login = $callback[1][1];
		$player = $this->maniaControl->getPlayerManager()->getPlayer($login);
		if ($player) {
			$actionArray = explode('.', $callback[1][2]);
			var_dump($actionArray);
			$vote = $actionArray[2];
			if ($vote < 0 || $vote >= count($this->voteStruct))
				return;

			$voteValue = $this->voteStruct[$vote]["Value"];

			$this->handleVote($player, $voteValue);
			$this->buildVoteManialinkByPlayer($player, $vote);
		}
	}


	/**
	 * Open a Mx Karma Session
	 */
	private function yoxKarmaOpenSession($refresh = false)
	{
		if (!$this->maniaControl->getSettingManager()->getSettingValue($this, self::SETTING_YOX_KARMA_ACTIVATED)) {
			return;
		}

		$serverLogin = $this->maniaControl->getServer()->login; 
		$karmaSettingName = self::buildKarmaSettingName($serverLogin);
		$mxKarmaCode = $this->maniaControl->getSettingManager()->getSettingValue($this, $karmaSettingName);

		if (!$mxKarmaCode) {
			return;
		}

		$query = self::YOX_KARMA_URL . self::YOX_KARMA_AUTHENTICATE;
		$query .= '/' . $serverLogin;
		$query .= '/' . $mxKarmaCode;

		$this->connectionInProgress = true;

		$asyncHttpRequest = new AsyncHttpRequest($this->maniaControl, $query);
		$asyncHttpRequest->setContentType(AsyncHttpRequest::CONTENT_TYPE_JSON);
		$asyncHttpRequest->setCallable(function ($json, $error) use ($refresh) {
			$this->connectionInProgress = false;
			if ($error) {
				$this->maniaControl->getErrorHandler()->triggerDebugNotice('mx karma error: ' . $error);
				return;
			}
			$data = json_decode($json);
			if (!$data) {
				$this->maniaControl->getErrorHandler()->triggerDebugNotice('auth error' . $json);
				return;
			}
			if (isset($data->token)) {

				$this->token = $data->token;
				if (!$refresh || self::_DEBUG_API_CALL) {
					if (!$this->firstConnection)
						$this->maniaControl->getChat()->sendInformation("YoxKarma : Auth OK");
					$this->firstConnection = true;
				}
				if (!$refresh)
					$this->getYoxKarmaVotes();

				$this->karmaList->updateWidget();
			} else {
				$this->maniaControl->getChat()->sendChat("YoxKarma : Auth: error");
				Logger::logError("Error while authenticating on Mania-Exchange Karma");

				if ($data->data->message == "invalid server") {
					Logger::log("You need to get a Karma Key from MX with registering your server");
				} else {
					$this->maniaControl->getErrorHandler()->triggerDebugNotice('auth error ' . json_encode($data->Message));
				}

				$this->connectionInProgress = false;
			}
		});

		$asyncHttpRequest->getData(1000);
	}




	/**
	 * Summary of calculateFinalRating
	 * @param YoxVote[] $playerVotes
	 * @return string[]
	 */
	private function getLoginList()
	{
		$players = $this->maniaControl->getPlayerManager()->getPlayers();
		if (count($players) == 0)
			return [];

		$logins = array_map(function ($player) {
			return $player->login;
		}, $players);

		$logins = array_values($logins);

		return $logins;
	}

	public function getVotesFromLogins()
	{
		$logins = $this->getLoginList();

		$json = json_encode((object)[
			"mapuid" => $this->currentMap->uid,
			"players" => $logins
		]);



		$asyncRequest = $this->prepareQuery(self::YOX_KARMA_URL . self::YOX_KARMA_GET_MAP_RATING, $json, function ($json, $error) {
			if ($error) {
				$this->maniaControl->getErrorHandler()->triggerDebugNotice('mx karma error ' . $error);
				return;
			}
			$data = json_decode($json);
			if (!$data) {
				$this->maniaControl->getErrorHandler()->triggerDebugNotice('parse error' . $json);
				return;
			}
			if (self::_DEBUG_API_CALL)
				Logger::log(var_export($data, true));
			if (is_array($data)) {
				foreach ($data as $votes) {
					$this->votes[$votes->loginPlayer] = new YOXVote($votes->loginPlayer, $votes->playtime, $votes->vote);
					$this->debugChat("Your vote : " . $votes->vote . " - PlayTime : " . $votes->playtime, $votes->loginPlayer);
				}

				foreach ($this->maniaControl->getPlayerManager()->getPlayers() as $player) {
					if (!isset($this->votes[$player->login]))
						$this->votes[$player->login] = new YOXVote($player->login, 0, -1);
				}


				Logger::logInfo('MX-Karma Votes successfully fetched!');
			} else {
				// Problem occurred
				if (isset($data->Message))
					Logger::logError('Error while fetching votes: ' . $data->Message);


				$this->debugChat("No votes found");
			}
		});


		$asyncRequest->postData();
	}



	public function getComputedKarma()
	{

		$url = self::YOX_KARMA_URL . str_replace("<map>", $this->currentMap->uid, self::YOX_KARMA_GET_COMPUTED);


		$asyncRequest = $this->prepareQuery($url, null, function ($json, $error) {
			if ($error) {
				$this->maniaControl->getErrorHandler()->triggerDebugNotice('mx karma error ' . $error);
				return;
			}
			$data = json_decode($json);
			if (!$data || !isset($data->Value)) {
				//$this->maniaControl->getErrorHandler()->triggerDebugNotice('parse error' . $json);
				return;
			}

			$this->currentComputedKarma = floatval($data->Value);
			$this->nbTotalVotes = intval($data->Nb);
			if ($this->maniaControl->getSettingManager()->getSettingValue($this, self::SETTING_WIDGET_ENABLE)) {
				$this->buildManialink($this->currentMap, true);
			}

			$this->karmaList->updateWidget();
		});
		$asyncRequest->getData();
	}


	/**
	 * Fetch the mxKarmaVotes for the current map
	 */
	public function getYoxKarmaVotes(Player $player = null)
	{
		if (!$this->maniaControl->getSettingManager()->getSettingValue($this, self::SETTING_YOX_KARMA_ACTIVATED)) {
			return;
		}

		if (!isset($this->token)) {
			if (!isset($this->connectionInProgress) || !$this->connectionInProgress) {
				$this->yoxKarmaOpenSession();
			}
			return;
		}

		$this->getVotesFromLogins();
		$this->getComputedKarma();
	}


	/**
	 * Handle Begin Map Callback
	 */
	public function handleBeginMap()
	{
		if (isset($this->currentMap)) {
			$this->postKarmaVotes($this->currentMap);
			$this->previousMap = $this->currentMap;
			$this->currentMap = $this->maniaControl->getMapManager()->getCurrentMap();

			$this->debugChat("handleBeginMap");
			$this->debugChat("Previous map : " . $this->previousMap->name);
			$this->debugChat("Current map : " . $this->currentMap->name);
		}
		$this->currentComputedKarma = 0;
		$this->votes = [];
		$this->nbTotalVotes = 0;
		foreach ($this->playtimes as $login => $playtime)
			$playtime->reset();


		// Get Karma votes at begin of map
		$this->getYoxKarmaVotes();

		if ($this->maniaControl->getSettingManager()->getSettingValue($this, self::SETTING_WIDGET_ENABLE)) {
			// Build karma manialink
			$this->buildManialink($this->currentMap, true);
		}
	}



	/**
	 * Summary of prepareQuery
	 * @param mixed $url
	 * @param mixed $content
	 * @param callable $callback
	 * @return AsyncHttpRequest
	 */
	public function prepareQuery($url, $content, $callback = null)
	{
		if (self::_DEBUG_API_CALL) {
			$url .= "?XDEBUG_SESSION_START=1";
		}
		$asyncRequest = new AsyncHttpRequest($this->maniaControl, $url);
		$asyncRequest->setContentType($asyncRequest::CONTENT_TYPE_JSON);
		$asyncRequest->setCallable($callback);
		$asyncRequest->setContent($content);
		$asyncRequest->setHeaders([
			"Authorization: Bearer " . $this->token
		]);

		return $asyncRequest;
	}



	/**
	 * Post the Karma votes to MX-Karma
	 *
	 * @param Map   $map
	 * @param array $votes
	 * @param bool  $import
	 */
	private function postKarmaVotes(Map $map, $import = false)
	{
		if (!isset($this->token)) {
			if (!isset($this->connectionInProgress) || !$this->connectionInProgress) {
				$this->yoxKarmaOpenSession();
			}
			return;
		}

		$votes = [];
		foreach ($this->votes as $vote) {
			if (!isset($vote->{"changed"})) {
				Logger::log("Undefined vote->changed");
				Logger::log(var_export($vote));
			}
			if ($vote->changed)
				$votes[] = $vote->toJson();
		}
		if (empty($votes)) {
			return;
		}
		$data = (object)[
			"mapuid" => $map->uid,
			"votes" => $votes
		];

		$content = json_encode($data);
		$this->debugChat("Pushing votes to MX-Karma : {$content}");

		$asyncRequest = $this->prepareQuery(self::YOX_KARMA_URL . self::YOX_KARMA_PUSH_VOTES, $content, function ($json, $error) {
			if ($error) {
				$this->maniaControl->getErrorHandler()->triggerDebugNotice('mx karma error ' . $error);
				return;
			}
			$data = json_decode($json);
			if (!$data) {
				$this->maniaControl->getErrorHandler()->triggerDebugNotice('parse error ' . $json);
				return;
			}
			if (!isset($data->Message)) {
				Logger::logInfo('Votes successfully submitted!');
			} else {
				// Problem occurred
				Logger::logError("Error while updating votes: '{$data->Message}'");
			}
		});

		$asyncRequest->postData();
	}

	/**
	 * Handle PlayerConnect callback
	 *
	 * @param Player $player
	 */
	public function handlePlayerConnect(Player $player)
	{
		if (!$player)
			return;

		if (!(isset($this->playtimes[$player->login])))
			$this->playtimes[$player->login] = new YOXPlaytime(!$player->isSpectator);
		else
			if (!$player->isSpectator)
				$this->playtimes[$player->login]->connect();


		$existingObject = array_filter($this->votes, function ($vote) use ($player) {
			return $vote->login === $player->login;
		});



		$json = json_encode((object)[
			"mapuid" => $this->currentMap->uid,
			"players" => [$player->login]
		]);

		$this->buildManialink($this->currentMap);


		if (count($existingObject) === 0) {
			$asyncRequest = $this->prepareQuery(self::YOX_KARMA_URL . self::YOX_KARMA_GET_MAP_RATING, $json, function ($json, $error) use ($player) {
				if ($error) {
					$this->maniaControl->getErrorHandler()->triggerDebugNotice('mx karma error ' . $error);
					return;
				}


				$data = json_decode($json);
				if (!$data) {
					$this->maniaControl->getErrorHandler()->triggerDebugNotice('parse error' . $json);
					return;
				}
				if (self::_DEBUG_API_CALL)
					Logger::log(var_export($data, true));
				if (is_array($data)) {
					foreach ($data as $votes) {
						$this->votes[$votes->loginPlayer] = new YOXVote($votes->loginPlayer, $votes->playtime, $votes->vote);
						$this->debugChat("Your vote : " . $votes->vote . " - PlayTime : " . $votes->playtime, $votes->loginPlayer);
					}

					Logger::logInfo('MX-Karma Votes successfully fetched!');
				} else {
					// Problem occurred
					if (isset($data->Message))
						Logger::logError('Error while fetching votes: ' . $data->Message);
					$this->debugChat("No votes found");
				}
			});
			$asyncRequest->postData();
		}
	}


	public function handlePlayerInfosChanged(Player $player)
	{
		if (!isset($this->playtimes[$player->login]))
			return;

		if ($player->isSpectator)
			$this->playtimes[$player->login]->disconnect();
		else
			$this->playtimes[$player->login]->connect();
	}

	/**
	 * Handle PlayerDisconnect callback
	 *
	 * @param Player $player
	 */
	public function handlePlayerDisconnect(Player $player)
	{
		if (!$player)
			return;

		if (isset($this->playtimes[$player->login]))
			$this->playtimes[$player->login]->disconnect();
	}

	/**
	 * Handle a vote done by a player
	 *
	 * @param Player $player
	 * @param int    $vote
	 * @return bool
	 */
	private function handleVote(Player $player, $vote)
	{
		$this->debugChat($player->login . " : " . $vote);

		// Save vote

		// Update vote in MX karma array
		if ($this->maniaControl->getSettingManager()->getSettingValue($this, self::SETTING_YOX_KARMA_ACTIVATED) && isset($this->token)) {
			if (!isset($this->votes[$player->login]))
				$this->votes[$player->login] = new YOXVote($player->login, 0, $vote);
			else
				$this->votes[$player->login]->vote = $vote;

			$this->votes[$player->login]->changed = true;
		}

		$this->maniaControl->getCallbackManager()->triggerCallback(self::CB_KARMA_CHANGED);
		return true;
	}






	/**
	 * Every 5 hours, the plugin refresh the Auth token
	 * @return void
	 */
	public function handle5Hours()
	{
		if ($this->firstConnection) {
			$this->yoxKarmaOpenSession(true);
			$this->karmaList->updateWidget();
		}
	}


	/**
	 * Handle ManiaControl  Seconds Callback
	 */
	public function handle5Minutes()
	{
		$displayMxKarma = $this->maniaControl->getSettingManager()->getSettingValue($this, self::SETTING_WIDGET_DISPLAY_YOX);

		// Display the mx Karma if the setting is chosen and the MX session is available
		if ($displayMxKarma && isset($this->token)) {
			$this->getComputedKarma();
		}

		if ($this->maniaControl->getSettingManager()->getSettingValue($this, self::SETTING_WIDGET_ENABLE)) {
			// Build karma manialink
			$this->buildManialink($this->currentMap, true);
		}
	}

	//===============================================================================================================================================
	//==Debug========================================================================================================================================
	//===============================================================================================================================================


	private function debugChat($data, $export = false)
	{
		if (!self::_DEBUG_CHAT)
			return;

		if ($export)
			$this->maniaControl->getChat()->sendInformation(var_export($data, true));
		else
			$this->maniaControl->getChat()->sendInformation($data);
	}


	public function debugCallBack($struct)
	{
		if (is_array($struct)) {
			if ($struct[0] === "ManiaPlanet.ModeScriptCallbackArray" && $struct[1][0] != "Shootmania.UI.Properties") {
				if (isset($struct[1][0]) && is_string($struct[1][0])) {
					$this->maniaControl->getChat()->sendInformation("CB -> " . $struct[1][0]);
				}
			}
		}
	}


	//===============================================================================================================================================
	//==Build ManiaLinks=============================================================================================================================
	//===============================================================================================================================================




	private function buildVoteButton($frame, $voteStructIndex, $sourceX, $sourceY, $sourceWidth, $sourceHeight)
	{
		$backGround = new Quad();
		$label = new Label_Text();
		$frame->addChild($backGround);
		$frame->addChild($label);


		$backGround->setSize($sourceWidth - 2, 13);
		$backGround->setStyles("Bgs1", "BgTitle3_3");
		$backGround->setPosition($sourceX + $sourceWidth / 2, $sourceY - ($voteStructIndex * 12) - 13);  //-80, 70
		$backGround->setAlign("center", "center");
		$backGround->setZ(ManialinkManager::MAIN_MANIALINK_Z_VALUE + 2);
		//	$backGround->setScriptEvents(true);
		$backGround->setBackgroundColor("4EFF5FFF");
		$backGround->setColorize($this->voteStruct[$voteStructIndex]["BackColor"]);
		//	if ($karma == $i) {
		//		$backGround->setColorize('0f0');
		//	}
		$backGround->setAction(self::ACT_VOTE_CHOOSE . $voteStructIndex);

		$label->setAreaFocusColor("0000C700");
		$label->setAreaColor("0000C700");
		//$label->setAreaFocusColor($this->voteStruct[$voteStructIndex]["BackColor"]);
		$label->setTextSize(2);
		$label->setTextFont("Gotham/Gotham-Bold");
		$label->setSize($sourceWidth - 4, 10);
		$label->setPosition($sourceX + $sourceWidth / 2, $sourceY - ($voteStructIndex * 12) - 13);
		$label->setAlign("center", "center");
		//$label->setAreaFocusColor("2ABD70FF");
		$label->setZ(ManialinkManager::MAIN_MANIALINK_Z_VALUE + 3);
		$label->setTextId("vote_$voteStructIndex");
		$label->setAction(self::ACT_VOTE_CHOOSE . $voteStructIndex);
	}


	private function buildVoteManialinkByPlayer($player, $karma = -1)
	{
		$mlX = $this->maniaControl->getSettingManager()->getSettingValue($this, self::SETTING_VOTE_X);
		$mlY = $this->maniaControl->getSettingManager()->getSettingValue($this, self::SETTING_VOTE_Y);
		$mlWidth = $this->maniaControl->getSettingManager()->getSettingValue($this, self::SETTING_VOTE_WIDTH);
		$mlHeight = $this->maniaControl->getSettingManager()->getSettingValue($this, self::SETTING_VOTE_HEIGHT);

		$manialink = new ManiaLink(self::MLID_VOTEUI);

		$frame = new Frame();
		$manialink->addChild($frame);
		$frame->setPosition(0, 0, 2);
		$frame->setAlign("left", "top");

		$backgroundQuad = new Quad();
		$frame->addChild($backgroundQuad);
		$backgroundQuad->setSize($mlWidth, $mlHeight);
		$backgroundQuad->setStyles("Bgs1", "BgWindow2");
		$backgroundQuad->setPosition($mlX, $mlY);  //-80, 70
		$backgroundQuad->setAlign("left", "top");
		$backgroundQuad->setZ(ManialinkManager::MAIN_MANIALINK_Z_VALUE + 1);

		$titleLabel = new Label();
		$frame->addChild($titleLabel);
		$titleLabel->setText('$oMAP VOTE');


		$titleLabel->setSize($mlWidth, 10);
		$titleLabel->setPosition($mlX + $mlWidth / 2, $mlY - 2);

		$titleLabel->setTextSize(2.3);
		$titleLabel->setTextFont("Gotham/Gotham-Bold");
		$titleLabel->setAlign("center", "top");
		$titleLabel->setZ(ManialinkManager::MAIN_MANIALINK_Z_VALUE + 2);

		$dico = $manialink->getDico();

		$cpt = 0;
		foreach ($this->voteStruct as $vote) {
			$selectCode = "";
			if ($karma == $cpt)
				$selectCode = '$66f';

			//$dico->setEntry(Dico::LANG_FRENCH, "vote_" . $cpt, $vote["Symbol"] . " " . $selectCode . $vote["French"] . " " . $vote["Symbol"]);
			$dico->setEntry(Dico::LANG_ENGLISH, "vote_" . $cpt, $vote["Symbol"] . " " .  '$z$o' . $selectCode . $vote["English"] . ' $z' . $vote["Symbol"]);

			$this->buildVoteButton($frame, $cpt, $mlX, $mlY, $mlWidth, $mlHeight);



			++$cpt;
		}

		if ($player != null) {
			if (is_string($player))
				$login = $player;
			else
				$login = $player->login;

			$playTimeLabel = new Label();
			$frame->addChild($playTimeLabel);
			if (isset($this->votes[$login])) {

				$text = '$o$nYour current vote weight is : $66f';
				if ($this->votes[$login]->playTime == 10)
					$text .= "1.0 (max)";
				else
					$text .= "0." . $this->votes[$login]->playTime;

				if ($this->votes[$login]->incremented && $this->votes[$login]->playTime < 10)
					$text .= ' $0f0 (+0.1)';




				$playTimeLabel->setText($text);
			}

		//	$playTimeLabel->setPosition($mlX + 2, $mlY - $mlHeight + 7.5);
			$playTimeLabel->setAlign("center", "top");
			$playTimeLabel->setZ(ManialinkManager::MAIN_MANIALINK_Z_VALUE + 2);
			$playTimeLabel->setTextSize(1);
			$playTimeLabel->setPosition($mlX + $mlWidth / 2, $mlY - $mlHeight + 7.7);
			
			
			$increasePlaytime = new Label();
			$frame->addChild($increasePlaytime);
		//	$increasePlaytime->setPosition($mlX + 2, );
			$increasePlaytime->setAlign("center", "top");
			$increasePlaytime->setZ(ManialinkManager::MAIN_MANIALINK_Z_VALUE + 2);
			$increasePlaytime->setTextSize(0.9);
			$increasePlaytime->setText('$i$aaaPlay more to increase it');
			$increasePlaytime->setPosition($mlX + $mlWidth / 2, $mlY - $mlHeight + 4.2);
		}




		$this->maniaControl->getManialinkManager()->sendManialink($manialink, $player);
	}



	/**
	 * Build Karma Gauge
	 * @param Map|MXMapInfo $map
	 * @param float $width
	 * @param float $height
	 * @param float $textSize
	 * @return Frame
	 */
	public function buildKarmaGauge($map, $width, $height, $textSize = 0.9, $karma = null, $totalVotes = 0, $sender = null)
	{
		// default elements
		$frame = new Frame();

		$karmaGauge = new Gauge();
		$frame->addChild($karmaGauge);
		$karmaGauge->setDrawBackground(false);
		$karmaGauge->setSize($width, $height);
		$karmaGauge->setZ(-1);

		$karmaLabel = new Label_Text();
		$frame->addChild($karmaLabel);
		$karmaLabel->setSize($width / 2, $height * $textSize);
		$karmaLabel->setStyle($this->maniaControl->getManialinkManager()->getStyleManager()->getDefaultLabelStyle());
		$karmaLabel->setTextColor('fff');
		$karmaLabel->setTextSize($textSize);
		$karmaLabel->setY(-$height / 50);
		$karmaLabel->setZ(1);


		if ($karma == null && $sender == $this) {
			$karma = $this->currentComputedKarma;
			$totalVotes = $this->nbTotalVotes;
		}



		$totalVotes = intval($totalVotes);
		if (!is_numeric($karma) || $totalVotes == 0) {
			// No Karma
			$karmaGauge->setColor('00fb');
			$karmaGauge->setRatio(0.);

			$karmaLabel->setText('-');
			return $frame;
		}

		// Karma available
		$karma = floatval($karma);
		$karmaText = '';
		$karmaText = '  ' . round($karma * 100.) . '% (' . $totalVotes . ')';

		$karmaColor = ColorUtil::floatToStatusColor($karma);
		$karmaGauge->setColor($karmaColor . '8');
		$karmaGauge->setRatio(0.15 + 0.85 * $karma);

		$karmaLabel->setText($karmaText);

		return $frame;
	}


	/**
	 * Build Karma Voting Manialink if necessary
	 *
	 * @param Map $map
	 * @param bool $forceBuild
	 */
	private function buildManialink(Map $map, $forceBuild = false)
	{
		$title = "Yox-Karma";
		$posX = $this->maniaControl->getSettingManager()->getSettingValue($this, self::SETTING_WIDGET_POSX);
		$posY = $this->maniaControl->getSettingManager()->getSettingValue($this, self::SETTING_WIDGET_POSY);
		$width = $this->maniaControl->getSettingManager()->getSettingValue($this, self::SETTING_WIDGET_WIDTH);
		$height = $this->maniaControl->getSettingManager()->getSettingValue($this, self::SETTING_WIDGET_HEIGHT);
		$labelStyle = $this->maniaControl->getManialinkManager()->getStyleManager()->getDefaultLabelStyle();
		$quadStyle = $this->maniaControl->getManialinkManager()->getStyleManager()->getDefaultQuadStyle();
		$quadSubstyle = $this->maniaControl->getManialinkManager()->getStyleManager()->getDefaultQuadSubstyle();

		$manialink = new ManiaLink(self::MLID_KARMA);

		$frame = new Frame();
		$manialink->addChild($frame);
		$frame->setPosition($posX, $posY);

		$backgroundQuad = new Quad();
		$frame->addChild($backgroundQuad);
		$backgroundQuad->setSize($width, $height);
		$backgroundQuad->setStyles($quadStyle, $quadSubstyle);

		$titleLabel = new Label();
		$frame->addChild($titleLabel);
		$titleLabel->setScale(0.9);
		$titleLabel->setStyle($labelStyle);
		$titleLabel->setText($title);
		$titleLabel->setTextSize(1);
		$titleLabel->setTextFont("Gotham/Gotham-Bold");
		$titleLabel->setTranslate(true);
		$titleLabel->setWidth(0.85 * $width);
		$titleLabel->setY(0.2 * $height);

		if ($map === null) {
			$map = $this->maniaControl->getMapManager()->getCurrentMap();
		}

		$karmaGauge = $this->buildKarmaGauge(
			$map,
			0.95 * $width,
			0.95 * $height,
			0.9,
			null,
			0,
			$this
		);
		if ($karmaGauge) {
			$frame->addChild($karmaGauge);
			$karmaGauge->setY(-0.15 * $height);
		}

		$this->maniaControl->getManialinkManager()->sendManialink($manialink);
	}



	//===============================================================================================================================================
	//==Basic plugin=================================================================================================================================
	//===============================================================================================================================================



	/**
	 * @see \ManiaControl\Plugins\Plugin::unload()
	 */
	public function unload()
	{
		$this->maniaControl->getManialinkManager()->hideManialink(self::MLID_KARMA);
	}

	/**
	 * Build the Karma Setting Name for the given Server Login
	 *
	 * @param string $serverLogin
	 * @return string
	 */
	private static function buildKarmaSettingName($serverLogin)
	{
		return '$l[https://karma.yoxclan.fr/servertokens/generate/' . $serverLogin . ']Yox Karma Token for your servers$l';
	}

	/**
	 * @see \ManiaControl\Plugins\Plugin::getId()
	 */
	public static function getId()
	{
		return self::ID;
	}

	/**
	 * @see \ManiaControl\Plugins\Plugin::getName()
	 */
	public static function getName()
	{
		return self::NAME;
	}

	/**
	 * @see \ManiaControl\Plugins\Plugin::getVersion()
	 */
	public static function getVersion()
	{
		return self::VERSION;
	}

	/**
	 * @see \ManiaControl\Plugins\Plugin::getAuthor()
	 */
	public static function getAuthor()
	{
		return self::AUTHOR;
	}

	/**
	 * @see \ManiaControl\Plugins\Plugin::getDescription()
	 */
	public static function getDescription()
	{
		return 'Plugin offering Karma Voting for Maps.';
	}
}
