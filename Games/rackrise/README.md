# Rackrise

An idle builder for LAN Party. You run one cage in a server farm: fill the rack, keep it cool, keep the power
and the budget in line, answer what goes wrong, and grow the cage.

## How to play

- **Start** by picking a site and a starting budget. The site sets the climate, the price of power, the rent
  and what customers pay; the budget sets your cash and your credit line. A seed makes the run repeatable.
- **Build.** Pick a part, then a slot in the rack. Servers earn; switches give them ports; power units feed
  them; a battery carries the rack through an outage; blanking panels keep hot air from coming back round.
  A part has to fit the rack, the rack's power and the cage's feed before it goes in.
- **Watch the heat.** Every rack has an inlet temperature. Hot servers slow down and earn less; hotter still,
  they shut themselves off until the rack cools. Add a cooler bay or cooling upgrades, or sell something.
- **Answer alerts.** Heatwaves, power cuts, failed fans and drives, traffic spikes and worse turn up on the
  Alerts tab with a deadline and two or three answers, each with its price. Ignored alerts cost more.
- **Grow.** Each standing (Closet, Cage, Suite, Hall, Campus) needs a day's revenue, a reputation and some
  kit. A higher standing unlocks parts, upgrades and more bays.
- **Idle.** Time keeps running while you are away, up to 120 game days, at half revenue unless you have
  hired remote hands. If the cash stays under the credit line for three game days, the cage is repossessed.
- **Score:** your best full day of server revenue, in dollars. Each budget has its own table.
- Keyboard: Tab and Enter (or Space) work everywhere. **Install** puts a part in the lowest slot that takes
  it; **Place by hand** lets you pick the slot on the cage; Escape stops placing.

## Files

| File | What it is |
|---|---|
| `rackrise-catalog.js` | every number: parts, sites, budgets, upgrades, standings, threats |
| `rackrise-core.js` | the rules: no DOM, seeded, tested under `node:test` |
| `rackrise-view.js` | layout, hit testing and the canvas renderer |
| `rackrise-sprites.js`, `parts/` | rendered art and where each LED sits: built by `tools/rackrise/` |
| `rackrise.js`, `rackrise.css`, `index.html` | the page |

## Credits

Original game, art and text for LAN Party. Every part is modelled from scratch in Blender to rack-standard
sizes (19-inch panels, 1U = 44.45 mm); no vendor's name, logo or design is used. Code MIT, content CC-BY-4.0.
