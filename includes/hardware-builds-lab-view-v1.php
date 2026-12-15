<section id="vp3-hardware-lab" aria-label="Hardware Prototype Lab" hidden>
  <div class="lab-head">
    <div><div class="lab-kicker">Private workspace</div><h2 tabindex="-1">Prototype Lab</h2></div>
    <button type="button" data-lab="picker" aria-controls="vp3-lab-projects" aria-expanded="false" hidden>Projects</button>
    <button type="button" data-lab="back">Back to builds</button>
  </div>
  <div class="lab-notice" data-lab="notice" role="status" aria-live="polite"></div>
  <button type="button" data-lab="retry" hidden>Retry opening lab</button>
  <div data-lab="work" hidden>
    <div class="lab-bar" id="vp3-lab-projects">
      <label>Starter design<select data-lab="profile"></select></label>
      <button type="button" data-lab="new">New project</button>
      <label>My prototypes<select data-lab="projects"></select></label>
      <button type="button" data-lab="open">Open</button>
    </div>
    <div class="lab-project">
      <label>Project name<input type="text" maxlength="80" data-lab="name"></label>
      <span data-lab="version"></span>
      <button type="button" data-lab="copy">Make a copy</button>
      <button type="button" data-lab="save" class="lab-main">Save prototype</button>
    </div>
    <div class="lab-layout">
      <div class="lab-left">
        <div class="lab-screen">
          <div class="lab-row lab-monitor"><strong data-lab="title"></strong><span data-lab="signal">Design</span></div>
          <svg viewBox="0 0 600 360" role="img" tabindex="0" aria-label="3D assembly. Use arrow keys to rotate and tilt, plus or minus to zoom and Home to reset. Select components below."></svg>
          <div class="lab-row lab-views" role="group" aria-label="3D view controls">
            <button type="button" data-view="left" aria-label="Rotate left">↶</button>
            <button type="button" data-view="right" aria-label="Rotate right">↷</button>
            <button type="button" data-view="out" aria-label="Zoom out">−</button>
            <button type="button" data-view="in" aria-label="Zoom in">+</button>
            <button type="button" data-view="explode" aria-pressed="false">Explode</button>
            <button type="button" data-view="reset">Reset</button>
          </div>
          <div class="lab-tip">Drag to rotate · Select a part to inspect</div>
        </div>
        <div data-lab="stats" class="lab-stats" aria-live="polite"></div>
        <div data-lab="slots" class="lab-row" role="group" aria-label="Inspect parts"></div>
        <div data-lab="inspect" class="lab-inspect"></div>
        <p>Illustrative geometry and estimates in USD. Physical fit, peak current, firmware and real battery life need separate checks.</p>
      </div>
      <div class="lab-right">
        <div class="lab-tabs" role="group" aria-label="Prototype tools">
          <button type="button" data-tool="design">Design</button>
          <button type="button" data-tool="test">Simulate</button>
          <button type="button" data-tool="review">Review</button>
          <button type="button" data-tool="history">History</button>
        </div>
        <div class="lab-check" data-lab="checks" role="status"></div>
        <section data-pane="design" aria-label="Component selection">
          <div class="lab-pair">
            <label>Budget ($)<input type="number" data-lab="budget" min="0" max="999999.99" step=".01" inputmode="decimal"></label>
            <label>Trigger (%)<input type="number" data-lab="threshold" min="10" max="100" inputmode="numeric"></label>
          </div>
          <div data-lab="components"></div>
          <label>Design notes<textarea rows="2" data-lab="notes" maxlength="1200" placeholder="What should this prototype do?"></textarea></label>
        </section>
        <section data-pane="test" aria-label="Virtual tests" hidden>
          <h3>Virtual test</h3>
          <p data-lab="rules"></p>
          <div class="lab-pair">
            <label><span data-lab="reading"></span><input type="number" min="0" max="100" inputmode="numeric" data-lab="level" value="80"></label>
            <label>Battery (%)<input type="number" min="0" max="100" inputmode="numeric" data-lab="battery" value="100"></label>
            <label>Component fault<select data-lab="fault"></select></label>
            <label>Connection<select data-lab="online"><option value="yes">Online</option><option value="no">Offline</option></select></label>
          </div>
          <div class="lab-row">
            <button type="button" data-lab="sample" class="lab-main">Add sample</button>
            <button type="button" data-lab="scenario">Run scenario</button>
            <button type="button" data-lab="undo">Undo sample</button>
            <button type="button" data-lab="clear">Clear</button>
          </div>
          <p>Run scenario replaces the samples with two crossings, a fault and recovery. All alerts stay in this simulation.</p>
          <div data-lab="result" aria-live="polite"></div>
          <div class="lab-row"><button type="button" data-lab="record" class="lab-main">Save test</button><span data-lab="recordHint"></span></div>
          <div data-lab="timeline"></div>
        </section>
        <section data-pane="review" aria-label="Engineering review" hidden>
          <h3>Engineering review</h3>
          <p>Automatic design checks and test guidance. For an Agent review, add the design summary and test counts to your chat draft. You decide when to send.</p>
          <div data-lab="advice"></div>
          <button type="button" data-lab="discuss" class="lab-main">Draft Agent review</button>
        </section>
        <section data-pane="history" aria-label="Project history" hidden>
          <div data-lab="versions"></div>
          <div class="lab-row">
            <button type="button" data-lab="older">Load older records</button>
            <button type="button" data-lab="archive">Archive project</button>
          </div>
        </section>
      </div>
    </div>
  </div>
</section>
