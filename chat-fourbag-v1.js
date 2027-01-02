(() => {
  'use strict';
  const config = window.VP3_FOURBAG_V1;
  window.VP3ConnectionCardV1?.({
    config, key:'fourbag', role:'connected-sites', prefix:'vp3-fb-', label:'Fourbag',
    dialogId:'vp3FourbagDialog', changeEvent:'vp3:fourbag-player-changed', activationKey:'enabled',
    status:connected => connected ? 'Player connected' : 'Player connection',
    detail:'Check your player, game results and agent activity.', present
  });
  function present({node,button,link,timestamp,settings}) {
    const number = new Intl.NumberFormat(undefined, {maximumFractionDigits:1});
    const actions = {message:'Message', invite:'Invitation', schedule:'Schedule game', rsvp:'RSVP', presence:'Presence', register:'Registration'};
    const statuses = {pending:'Pending approval', completed:'Completed', declined:'Declined', cancelled:'Cancelled', expired:'Expired'};

    function playerView(data, detail) {
      const body = node('div', 'summary');
      const head = node('div', 'head');
      const player = data.player;
      const name = String(player?.name || 'Fourbag player');
      const portrait = node('div', 'portrait');
      portrait.setAttribute('aria-hidden', 'true');
      const canvas = node('canvas');
      canvas.width = 192;
      canvas.height = 256;
      portrait.textContent = name.trim().split(/\s+/).slice(0,2).map(word => Array.from(word)[0]).join('').toUpperCase();
      canvas.dataset.initials = portrait.textContent;
      if (player?.character && window.VP3FourbagCharacter?.paint(canvas, player.character)) portrait.replaceChildren(canvas);
      const identity = node('div', 'identity');
      identity.append(node('span', 'eyebrow', 'Fourbag'), node('strong', 'player', name),
        node('span', 'connected', 'Connected'));
      const time = timestamp(data.updated_at, true);
      if (time) identity.append(node('span', 'time', 'Updated ' + time));
      head.append(portrait, identity);
      body.append(head);

      const stats = data.stats;
      if (stats && data.results_allowed) {
        const grid = node('dl', 'stats');
        grid.setAttribute('data-fourbag-stats', '');
        for (const [label,value] of [['Games',stats.games], ['Wins',stats.wins], ['Points',stats.points],
          ['Hit rate',stats.hits_pct], ['Ties',stats.ties], ['Throws',stats.throws]]) {
          if (!Number.isFinite(value) || (!detail && grid.childElementCount >= 4)) continue;
          const cell = node('div');
          cell.append(node('dt', '', label), node('dd', '', number.format(value) + (label === 'Hit rate' ? '%' : '')));
          grid.append(cell);
        }
        body.append(grid);
        if (detail && stats.ranks?.length) {
          body.append(node('h3', 'heading', 'Rankings'));
          for (const rank of stats.ranks) {
            const line = node('div', 'row');
            line.append(node('span', '', rank.mode), node('strong', '', '#' + rank.rank));
            body.append(line);
          }
        }
        if (stats.recent?.length) {
          body.append(node('h3', 'heading', detail ? 'Recent games' : 'Last game'));
          for (const game of stats.recent.slice(0,detail ? 5 : 1)) {
            const line = node('div', 'row');
            const hits = Number.isFinite(game.hits) && Number.isFinite(game.bags) ? ' · ' + game.hits + '/' + game.bags + ' hits' : '';
            line.append(node('span', '', game.mode), node('strong', '', [game.outcome,
              Number.isFinite(game.points) ? number.format(game.points) + ' pts' : ''].filter(Boolean).join(' · ') + hits));
            body.append(line);
          }
        }
      } else {
        body.append(node('p', 'note', data.results_allowed ? 'Stats are temporarily unavailable.' : 'Allow results in Fourbag Connect to see your stats.'));
      }

      const activity = node('section', 'activity');
      activity.setAttribute('data-fourbag-activity', '');
      activity.append(node('h3', 'heading', 'Agent activity'));
      const entries = Array.isArray(data.activity) ? data.activity : [];
      if (!entries.length) activity.append(node('p', 'note', data.partial ? 'Activity is temporarily unavailable.' : 'No recent actions.'));
      for (const item of entries.slice(0,detail ? 12 : 2)) {
        const line = node('div', 'row');
        const description = node('div','', actions[item.action] || 'Action');
        description.append(node('small', 'time', timestamp(item.at)));
        const badge = node('span', 'badge', statuses[item.status] || 'Unknown');
        badge.dataset.status = item.status;
        line.append(description, badge);
        activity.append(line);
      }
      body.append(activity);
      if (data.partial) body.append(node('p', 'note', 'Some updates are unavailable. Refresh to check again.'));
      return body;
    }

    return {
      summary:playerView,
      ready:data => Boolean(data.player),
      inactive(card) {
        card.append(node('p','note','Enable Connected Sites to see your Fourbag player and stats.'),
          button('Connected Sites settings','settings',settings));
      },
      dialog(current,content,nav) {
        if (current?.linked && current.enabled && current.player) {
          content.append(playerView(current,true));
          nav.append(link('Review in Fourbag ↗︎',config.fourbagUrl));
        } else if (current) {
          const help = {paused:'Resume this player in Connections.',off:'Connect a player to see stats, game results and agent activity.',
            expired:'Reconnect your Fourbag player to get updates.', unavailable:'Fourbag is temporarily unavailable.'};
          content.append(node('p','note', current.enabled === false && current.linked
            ? 'Enable Connected Sites to use the Fourbag specialist.' : help[current.state] || help.unavailable));
          if (current.linked && current.enabled === false && window.VP3SpecialistManagement?.open) {
            nav.append(button('Connected Sites settings','settings',settings));
          }
        }
        nav.append(link(current?.state === 'off' ? 'Connect player ↗︎' : 'Manage connection ↗︎', config.manageUrl));
      }
    };
  }
})();
