(() => {
  'use strict';

  const config = window.VP3_FITNESS_CARD_V1;
  window.VP3ConnectionCardV1?.({
    config, key:'fitness', role:'fitness', prefix:'vp3-fit-', label:'Fitness Specialist',
    dialogId:'vp3FitnessDialog', changeEvent:'vp3:fitness-card-changed', activationKey:'active',
    marker:'VP3 Fitness connected.',
    status:connected => connected ? 'Account connected' : 'Connect VP3 Fitness',
    detail:'Review the workouts and nutrition reports you share.', present
  });

  function present({node,link,timestamp}) {
    const number = new Intl.NumberFormat(undefined, {maximumFractionDigits:1});
    // Preserve the calendar day from the approved report, including on devices west of UTC.
    const date = new Intl.DateTimeFormat(undefined, {month:'short',day:'numeric',year:'numeric',timeZone:'UTC'});
    function day(value) {
      const d = new Date(value + 'T00:00:00Z');
      return Number.isFinite(+d) ? date.format(d) : '';
    }
    function duration(seconds) {
      if (!Number.isFinite(seconds)) return '';
      const minutes = Math.floor(seconds / 60), rest = seconds % 60;
      return [minutes && number.format(minutes) + ' min', (rest || !minutes) && rest + ' sec'].filter(Boolean).join(' ');
    }
    function header(data) {
      const head = node('div','head');
      const mark = node('span','mark');
      mark.setAttribute('aria-hidden','true');
      const caption = node('div','identity');
      caption.append(node('strong','title','VP3 Fitness'),
        node('span','status',data.enabled ? 'Connected · Specialist active' : 'Account connected'));
      const at = timestamp(data.updated_at,true);
      if (at) caption.append(node('span','time','Updated ' + at));
      head.append(mark,caption);
      return head;
    }
    function row(title,value) {
      const line = node('div','row');
      line.append(node('span','',title),node('strong','value',value));
      return line;
    }
    function sharing(title,on) {
      const cell = node('div','share');
      cell.append(node('span','',title), node('strong',on ? 'on' : 'off',on ? 'On' : 'Off'));
      return cell;
    }
    function workouts(w,detail) {
      const block = node('section','report');
      block.dataset.fitnessWorkout = '';
      block.append(node('h3','heading','Latest shared workout'));
      const latest = w.latest;
      if (latest) {
        const line = row(timestamp(latest.started), duration(latest.seconds) + ' total');
        if (latest.move) line.firstChild.append(node('small','time','Top move · ' + latest.move));
        block.append(line);
      }
      const span = day(w.start_day) + ' – ' + day(w.end_day) + ' UTC';
      block.append(node('h3','heading','Shared workouts · 7 days'), node('small','time',span));
      const metrics = node('dl','stats');
      for (const [label,value] of [['Workouts',w.count],['Time',duration(w.seconds)],['Sets',w.sets],['Reps',w.reps]]) {
        if (label === 'Time' ? !value : !Number.isFinite(value)) continue;
        const cell = node('div');
        cell.append(node('dt','',label),node('dd','',label === 'Time' ? value : number.format(value)));
        metrics.append(cell);
      }
      block.append(metrics);
      if (detail && (Number.isFinite(w.sets) || Number.isFinite(w.reps))) {
        block.append(node('small','time','Sets and reps include detailed reports only.'));
      }
      return block;
    }
    function nutrition(n) {
      const block = node('section','report');
      block.dataset.fitnessNutrition = '';
      block.append(node('h3','heading','Latest shared nutrition'));
      const info = [Number.isFinite(n.kcal) ? number.format(n.kcal) + ' kcal' : '',
        Number.isFinite(n.water_ml) ? number.format(n.water_ml) + ' ml water' : ''].filter(Boolean);
      const line = row(day(n.day), info.join(' · '));
      if (n.partial) line.firstChild.append(node('small','time','Partial report'));
      block.append(line);
      return block;
    }
    function summary(data,detail) {
      const body = node('div','summary');
      body.append(header(data));
      const shares = node('div','sharing');
      const exercise = data.workouts_allowed === true, food = data.nutrition_allowed === true;
      shares.append(sharing('Workout sharing',exercise),sharing('Nutrition sharing',food));
      body.append(shares);

      if (!exercise && !food) {
        body.append(node('p','note','Choose which reports to share in Reports & consent. Workouts and nutrition have separate permissions.'));
      }
      if (exercise) body.append(data.workouts ? workouts(data.workouts,detail)
        : node('p','note','No shared workouts yet. Choose a completed workout in VP3 Fitness.'));
      if (food) body.append(data.nutrition ? nutrition(data.nutrition)
        : node('p','note','No shared nutrition yet. Approve a day in Food & Diet in VP3 Fitness.'));

      const labels = {workout_review:'Workout review',weekly_review:'Weekly review',nutrition_review:'Nutrition review'};
      const activity = Array.isArray(data.activity) ? data.activity.filter(item =>
        item?.status === 'posted' && Object.hasOwn(labels,item.action) && (item.action === 'nutrition_review' ? food : exercise)) : [];
      if (activity.length) {
        const section = node('section','report');
        section.dataset.fitnessActivity = '';
        section.append(node('h3','heading','Agent activity'));
        for (const item of activity.slice(0,detail ? 10 : 2)) {
          const line = row(labels[item.action],'Posted');
          line.firstChild.append(node('small','time',timestamp(item.at)));
          section.append(line);
        }
        body.append(section);
      }
      return body;
    }
    function inactive(card,data) {
      const help = {
        slots_exceeded:'All your specialist slots are in use. Free a slot to activate Fitness.',
        package_unavailable:'Your plan needs Fitness access and a free specialist slot.',
        no_extra_slots:'Your plan needs an Extra Value specialist slot.',
        platform_disabled:'An administrator has disabled the Fitness specialist.',
        account_disabled:'An administrator has disabled the Fitness specialist for your account.',
        upgrade_required:'An administrator needs to run the VP3 database upgrade.'
      };
      card.append(header(data), node('p','note',data.can_enable
        ? 'Activate the Fitness specialist in Connections to review your shared reports. This uses one specialist slot.'
        : help[data.reason] || 'Review Fitness access in Connections to activate the specialist.'));
      card.append(link(data.can_enable ? 'Activate Fitness Specialist' : 'Manage connection',config.manageUrl));
    }
    function dialog(data,content,nav) {
      if (data?.linked && data.enabled) {
        content.append(summary(data,true));
        nav.append(link('Reports & consent ↗︎',config.reportsUrl),link('Open VP3 Fitness ↗︎',config.fitnessUrl));
      } else if (data) {
        const hints = {off:'Connect VP3 Fitness to review your shared reports.',
          pending:'Finish signing in to Fitness with your VP3 account.',
          linked:'Activate the Fitness specialist in Connections.'};
        content.append(node('p','note',hints[data.state] || 'Fitness is temporarily unavailable.'));
      }
      nav.append(link(data?.state === 'off' ? 'Connect VP3 Fitness ↗︎' : 'Manage connection ↗︎',config.manageUrl));
    }
    return {summary,inactive,dialog,ready:data => data.active === true};
  }
})();
