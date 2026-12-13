# SPDX-License-Identifier: MIT
"""Rackrise's hardware, one function per part, at real size.

Dimensions follow EIA-310 (1U = 44.45 mm, 482.6 mm panels) and the common sizes of drive carriers and
connectors. Nothing here copies a vendor's bezel: the layouts are generic and carry no name or logo.
Each function returns a kit.Part; build.py renders it and records its LEDs.
"""
from kit import BODY, PANEL, U, Part

B0, B1 = BODY


def _body(p, mat="black", cuts=(), holes=(), z0=0.5, z1=None, thick=14.0):
    return p.plate(B0, B1, z0, (p.h - 0.5) if z1 is None else z1, mat, thick=thick, cuts=cuts, holes=holes)


def node1u(lit=False):
    """1U compute node: four 2.5 in bays, a hex-perforated intake, a control cluster."""
    p = Part("node1u", PANEL, U, lit)
    p.ears()
    cuts = [(26, 181, 4.5, 40, 9.0), (190, 392, 5.5, 39, 4.0)]
    cuts += p.usb(416, 30) + p.usb(416, 21)
    _body(p, cuts=cuts, holes=[(441, 30, 4.6, 3.0)])
    p.box(26, 181, 4.5, 40, 8.6, 9.0, "void")
    for r in range(2):
        for c in range(2):
            p.bay(27 + c * 77, 5.2 + r * 17.2, 76, 16.8)
    p.hexvent(190, 392, 5.5, 39, 2.2)
    p.cyl(441, 30, 3.9, 0.4, 2.6, "plastic")
    p.led(441, 30, "power", w=2.2, y=0.4)
    p.led(432, 12, "status")
    p.led(441, 12, "act")
    p.led(450, 12, "fault")
    p.box(402, 407, 8, 36, -0.4, 0.4, "label", bevel=0.3)
    return p


def store2u(lit=False):
    """2U storage server: twelve 3.5 in bays, three rows of four."""
    p = Part("store2u", PANEL, 2 * U, lit)
    p.ears()
    p.box(B0, B1, 0.5, p.h - 0.5, 7.0, 14.0, "void")
    p.box(B0, B1, 0.5, 1.6, 0.0, 14.0, "black")
    p.box(B0, B1, p.h - 1.6, p.h - 0.5, 0.0, 14.0, "black")
    for r in range(3):
        for c in range(4):
            p.bay(B0 + c * 110, 1.6 + r * 28.6, 110, 28.5)
    p.led(8.7, U, "power", y=-1.2)
    p.led(PANEL - 8.7, U, "status", y=-1.2)
    return p


def dense2u(lit=False):
    """2U four-node chassis: twenty-four upright 2.5 in bays; a power button per node on the ears."""
    p = Part("dense2u", PANEL, 2 * U, lit)
    p.ears()
    p.box(B0, B1, 0.5, p.h - 0.5, 7.0, 14.0, "void")
    p.box(B0, B1, 0.5, 4.6, 0.0, 14.0, "black")
    p.box(B0, B1, p.h - 4.6, p.h - 0.5, 0.0, 14.0, "black")
    w = (B1 - B0) / 24
    for i in range(24):
        p.bay(B0 + i * w, 4.6, w, p.h - 9.2, tab="orange", vertical=True)
    for x in (8.7, PANEL - 8.7):
        for z in (22.2, 66.7):
            p.cyl(x, z, 3.4, -2.0, -1.2, "plastic")
            p.led(x, z, "power", w=1.8, y=-2.0)
    return p


def gpu4u(lit=False):
    """4U GPU server: a tall perforated intake over ten U.2 bays, with pull handles."""
    p = Part("gpu4u", PANEL, 4 * U, lit)
    p.ears()
    cuts = [(30, 452, 62, 171, 5.0), (26, 412, 6, 55, 9.0)]
    cuts += p.usb(436, 16) + p.usb(436, 25)
    _body(p, cuts=cuts, holes=[(436, 44, 5.0, 3.0)])
    p.hexvent(30, 452, 62, 171, 2.6, pitch=5.6, hole=2.2)
    p.box(26, 412, 6, 55, 8.6, 9.0, "void")
    for r in range(2):
        for c in range(5):
            p.bay(27.5 + c * 76.8, 7 + r * 24, 76.4, 23.6)
    p.cyl(436, 44, 4.3, 0.4, 2.6, "plastic")
    p.led(436, 44, "power", w=2.4, y=0.4)
    p.led(424, 35, "status")
    p.led(436, 35, "act")
    p.led(448, 35, "fault")
    for x in (44, 438):
        p.handle(x, 84, 150)
    p.box(30, 452, 58.4, 60.4, -0.5, 0.5, "teal", bevel=0.3)
    return p


def blade10u(lit=False):
    """10U blade chassis: sixteen half-height blades over a management strip."""
    p = Part("blade10u", PANEL, 10 * U, lit)
    p.ears()
    cuts = [(30, 150, 10, 48, 4.0), (332, 452, 10, 48, 4.0), (204, 278, 13, 45, 3.0)]
    _body(p, mat="charcoal", cuts=cuts)
    p.hexvent(30, 150, 10, 48, 2.2)
    p.hexvent(332, 452, 10, 48, 2.2)
    p.box(204, 278, 13, 45, 2.4, 3.0, "glass")
    p.led(241, 29, "screen", w=66, h=24, y=2.4)
    for i in range(6):
        p.led(166 + i * 6, 40, "status" if i < 4 else "fault", w=2.0)
        p.led(292 + i * 6, 40, "status" if i < 5 else "fault", w=2.0)
    bw, bh = (B1 - B0) / 8, 190.0
    for row, z0 in enumerate((58.0, 250.0)):
        for c in range(8):
            x0 = B0 + c * bw
            p.box(x0 + 0.8, x0 + bw - 0.8, z0 + 0.8, z0 + bh - 0.8, -2.0, 2.0, "black", bevel=0.8)
            p.slots(x0 + 6, x0 + bw - 6, z0 + 96, z0 + 162, -3.6, 14, bar=1.3, depth=1.6, vertical=False)
            for k in range(2):
                p.bay(x0 + 6 + k * 21.6, z0 + 8, 21.4, 80, tab="orange", vertical=True, y=-3.4)
            p.box(x0 + 8, x0 + bw - 8, z0 + 170, z0 + 183, -4.4, -2.0, "darksteel", bevel=1.0)
            p.box(x0 + 12, x0 + 24, z0 + 172.5, z0 + 180.5, -5.2, -4.4, "orange", bevel=0.5)
            p.led(x0 + bw - 14, z0 + 176.5, "power", w=2.0, y=-4.4)
            p.led(x0 + bw - 20, z0 + 176.5, "fault", w=2.0, y=-4.4)
    return p


def switch1u(lit=False):
    """1U switch: forty-eight RJ45 ports in four blocks, four SFP cages, a console port."""
    p = Part("switch1u", PANEL, U, lit)
    p.ears()
    cuts = []
    pitch, x = 13.9, 62.0
    ports = []
    for block in range(4):
        for c in range(6):
            px = x + block * (6 * pitch + 5.0) + c * pitch + pitch / 2
            ports.append(px)
            cuts += p.rj45(px, 29.4)
            cuts += p.rj45(px, 14.6, flip=True)
    sfps = [(425.5, 30.0), (441.5, 30.0), (425.5, 14.4), (441.5, 14.4)]
    for sx, sz in sfps:
        cuts += p.sfp(sx, sz)
    cuts += p.rj45(41, 14.6, flip=True)
    _body(p, cuts=cuts)
    for px in ports:
        p.led(px - 3.0, 38.6, "link", w=2.6, h=1.5)
        p.led(px + 3.0, 5.4, "link", w=2.6, h=1.5)
    for sx, sz in sfps:
        p.led(sx, sz + (7.4 if sz > 20 else -7.4), "link", w=2.6, h=1.3)
    p.box(33.5, 48.5, 22.4, 24.0, -0.5, 0.2, "blue", bevel=0.3)
    for i, role in enumerate(("power", "status", "act", "fault")):
        p.led(30 + i * 7.2, 32, role, w=2.2)
    p.cyl(53, 14.6, 2.0, -0.6, 0.6, "plastic")
    return p


def fw1u(lit=False):
    """1U firewall: a small screen with keys, eight copper ports, two SFP cages, an orange stripe."""
    p = Part("fw1u", PANEL, U, lit)
    p.ears()
    cuts = [(38, 104, 11, 33, 3.0), (416, 455, 7, 34, 4.0)]
    xs = [178 + i * 15.2 for i in range(8)]
    for px in xs:
        cuts += p.rj45(px, 19.5)
    for sx in (312.0, 329.0):
        cuts += p.sfp(sx, 19.5)
    cuts += p.rj45(360, 19.5)
    cuts += p.usb(387, 19.5)
    _body(p, mat="charcoal", cuts=cuts)
    p.box(B0, B1, 38.6, 43.6, -0.6, 1.0, "orange", bevel=0.3)
    p.box(38, 104, 11, 33, 2.4, 3.0, "glass")
    p.led(71, 22, "screen", w=60, h=16, y=2.4)
    for i in range(4):
        p.cyl(116 + (i % 2) * 11, 16.5 + (i // 2) * 11, 3.6, -1.2, 0.5, "plastic")
    for px in xs:
        p.led(px, 30.6, "link", w=2.6, h=1.5)
    for sx in (312.0, 329.0):
        p.led(sx, 30.6, "link", w=2.6, h=1.5)
    p.box(352.5, 367.5, 27.4, 29.0, -0.5, 0.2, "blue", bevel=0.3)
    p.hexvent(416, 455, 7, 34, 2.2)
    for i, role in enumerate(("power", "status", "fault")):
        p.led(398 + i * 6.4, 32.5, role, w=2.0)
    return p


def pdu1u(lit=False):
    """1U power strip: eight outlets, a breaker and a current display."""
    p = Part("pdu1u", PANEL, U, lit)
    p.ears()
    cuts = [(66, 98, 13, 31, 3.0)]
    outlets = [128 + i * 39.5 for i in range(8)]
    for ox in outlets:
        cuts.append((ox - 12.2, ox + 12.2, 13.2, 31.2, 9.0))
    _body(p, mat="charcoal", cuts=cuts)
    for ox in outlets:
        p.box(ox - 12.2, ox + 12.2, 13.2, 31.2, 8.4, 9.0, "plastic")
        for dx in (-6.2, 0.0, 6.2):
            p.box(ox + dx - 1.0, ox + dx + 1.0, 19.0, 25.4, 3.0, 8.4, "steel")
    p.box(66, 98, 13, 31, 2.4, 3.0, "glass")
    p.led(82, 22, "screen", w=27, h=13, y=2.4)
    p.box(34, 54, 12, 32, -3.2, 0.5, "plastic", bevel=1.0)
    p.box(36.5, 51.5, 22, 30, -4.2, -3.0, "red", bevel=0.8)
    p.led(108, 30, "power", w=2.2)
    p.led(108, 14, "fault", w=2.2)
    p.box(440, 456, 14, 30, -0.4, 0.4, "label", bevel=0.3)
    return p


def ups2u(lit=False):
    """2U UPS: a louvred bezel around a display module."""
    p = Part("ups2u", PANEL, 2 * U, lit)
    p.ears()
    p.box(B0, B1, 0.6, p.h - 0.6, 0.0, 14.0, "black")
    p.box(B0 + 1, B1 - 1, 2.0, p.h - 2.0, -6.0, 0.0, "charcoal", bevel=2.0)
    p.slots(34, 186, 10, p.h - 10, -9.4, 30, bar=2.0, depth=3.6, mat="charcoal")
    p.slots(296, 448, 10, p.h - 10, -9.4, 30, bar=2.0, depth=3.6, mat="charcoal")
    p.box(194, 288, 8, p.h - 8, -8.0, -6.0, "grey", bevel=1.2)
    p.box(208, 274, 36, 74, -8.6, -8.0, "glass", bevel=0.6)
    p.led(241, 55, "screen", w=60, h=32, y=-8.6)
    for i in range(3):
        p.cyl(222 + i * 19, 23, 4.4, -9.4, -8.0, "plastic")
    p.led(203, 23, "power", w=2.4, y=-8.0)
    p.led(279, 23, "fault", w=2.4, y=-8.0)
    return p


def patch1u(lit=False):
    """1U patch panel: twenty-four jacks in four groups under label strips."""
    p = Part("patch1u", PANEL, U, lit)
    p.ears()
    cuts, pitch = [], 15.5
    groups = []
    for g in range(4):
        gx = 42.0 + g * (6 * pitch + 10.0)
        groups.append(gx)
        for c in range(6):
            cuts += p.rj45(gx + c * pitch + pitch / 2, 17.0)
    _body(p, cuts=cuts)
    for gx in groups:
        p.box(gx + 1.5, gx + 6 * pitch - 1.5, 31.0, 37.6, -0.5, 0.3, "label", bevel=0.3)
        for c in range(1, 6):
            p.box(gx + c * pitch - 0.2, gx + c * pitch + 0.2, 31.0, 37.6, -0.6, 0.3, "grey")
    return p


def cable1u(lit=False):
    """1U cable manager: five steel hoops standing off a plain plate."""
    p = Part("cable1u", PANEL, U, lit)
    p.ears()
    _body(p, thick=6.0)
    rod = 3.0
    for i in range(5):
        cx = 81.0 + i * 80.0
        x0, x1, z0, z1, y = cx - 24, cx + 24, 6.0, 38.5, -34.0
        p.box(x0, x1, z1 - rod, z1, y, y + rod, "steel", bevel=1.2)
        p.box(x0, x1, z0, z0 + rod, y, y + rod, "steel", bevel=1.2)
        p.box(x0, x0 + rod, z0, z1, y, y + rod, "steel", bevel=1.2)
        p.box(x1 - rod, x1, z0, z1, y, y + rod, "steel", bevel=1.2)
        for xx in (x0, x1 - rod):
            for zz in (z0, z1 - rod):
                p.box(xx, xx + rod, zz, zz + rod, y, 0.5, "steel", bevel=1.0)
    return p


def kvm1u(lit=False):
    """1U console drawer: a recessed pull, two release latches."""
    p = Part("kvm1u", PANEL, U, lit)
    p.ears()
    _body(p, mat="charcoal", cuts=[(196, 286, 9, 35, 9.0)])
    p.box(196, 286, 9, 35, 8.6, 9.0, "void")
    p.box(200, 282, 27, 33.5, -1.0, 7.0, "darksteel", bevel=1.4)
    p.box(B0, B1, 40.2, 40.8, -0.3, 0.6, "void")
    for x in (58, 410):
        p.box(x, x + 26, 14, 30, -2.6, 0.5, "black", bevel=1.2)
        p.box(x + 4, x + 22, 17, 23, -3.4, -2.4, "teal", bevel=0.6)
    p.box(318, 372, 14, 30, -0.4, 0.4, "label", bevel=0.3)
    p.led(440, 22, "power")
    p.led(448, 22, "act")
    return p


def blank1u(lit=False):
    """1U blanking panel: a plain sheet with a pressed rib."""
    p = Part("blank1u", PANEL, U, lit)
    p.ears()
    _body(p, thick=4.0)
    p.box(52, PANEL - 52, 19.6, 24.8, -0.7, 0.4, "black", bevel=0.5)
    return p


RACK_W, RACK_H = 600.0, 2000.0
OPEN_X = (RACK_W - PANEL) / 2          # 58.7 mm: where a 19 in panel starts
OPEN_Z = 60.0                          # the bottom of rack unit 1
RACK_U = 42


def rack(lit=False):
    """A 42U, 600 mm cabinet with its front door off: posts, mounting rails with square holes, a
    perforated top and a plinth on feet."""
    p = Part("rack", RACK_W, RACK_H, lit)
    top = OPEN_Z + RACK_U * U
    p.box(OPEN_X, RACK_W - OPEN_X, OPEN_Z, top, 620.0, 624.0, "void")
    for x0, x1 in ((OPEN_X, OPEN_X + 3), (RACK_W - OPEN_X - 3, RACK_W - OPEN_X)):
        p.box(x0, x1, OPEN_Z, top, 4.0, 620.0, "black")
    p.box(OPEN_X, RACK_W - OPEN_X, OPEN_Z - 2, OPEN_Z, 4.0, 620.0, "charcoal")
    for x in (OPEN_X + 30, RACK_W - OPEN_X - 46):
        p.box(x, x + 16, OPEN_Z, top, 560.0, 566.0, "darksteel")
    for x0, x1 in ((0.0, OPEN_X - 0.5), (RACK_W - OPEN_X + 0.5, RACK_W)):
        p.box(x0, x1, 12.0, RACK_H, -34.0, 30.0, "black", bevel=2.5)
    p.box(OPEN_X - 0.5, RACK_W - OPEN_X + 0.5, top + 0.5, RACK_H, -32.0, 30.0, "black", bevel=2.0)
    p.box(OPEN_X - 0.5, RACK_W - OPEN_X + 0.5, 12.0, OPEN_Z - 2.5, -32.0, 30.0, "black", bevel=2.0)
    for x in (34.0, RACK_W - 34.0):
        p.cyl(x, 6.0, 17.0, -20.0, 14.0, "darksteel")
        p.box(x - 5, x + 5, 0.0, 14.0, -8.0, 2.0, "zinc")
    p.slots(120, RACK_W - 120, top + 18, RACK_H - 18, -37.6, 44, bar=3.0, depth=3.6, mat="black")
    for side in (0, 1):
        x0 = OPEN_X if side == 0 else RACK_W - OPEN_X - BODY[0]
        cx = x0 + (8.7 if side == 0 else BODY[0] - 8.7)
        cuts = []
        for u in range(RACK_U):
            for dz in (6.35, 22.225, 38.1):
                zz = OPEN_Z + u * U + dz
                cuts.append((cx - 4.75, cx + 4.75, zz - 4.75, zz + 4.75))
        p.plate(x0, x0 + BODY[0], OPEN_Z, top, "zinc", thick=2.4, y=2.0, cuts=cuts, bevel=0.0)
        p.box(x0, x0 + BODY[0], OPEN_Z, top, 5.0, 5.4, "void")
        for u in range(0, RACK_U + 1, 3):
            zz = OPEN_Z + u * U
            p.box(x0 + 0.5, x0 + BODY[0] - 0.5, zz - 0.25, zz + 0.25, 1.7, 2.0, "void")
    return p


COOLER_W = 300.0


def cooler(lit=False):
    """A 300 mm in-row cooler: a perforated door, a controller with a screen, a pull handle."""
    p = Part("cooler", COOLER_W, RACK_H, lit)
    p.box(0.0, COOLER_W, 12.0, RACK_H, -34.0, 30.0, "black", bevel=2.5)
    for x in (30.0, COOLER_W - 30.0):
        p.cyl(x, 6.0, 15.0, -20.0, 14.0, "darksteel")
    p.plate(8.0, COOLER_W - 8.0, 66.0, 1992.0, "silver", thick=8.0, y=-42.0,
            cuts=[(26, COOLER_W - 26, 96, 1690, 5.0), (96, 204, 1790, 1880, 3.0)], bevel=1.6)
    p.hexvent(26, COOLER_W - 26, 96, 1690, -39.4, pitch=9.0, hole=3.5, depth=2.0, mat="silver")
    p.box(96, 204, 1790, 1880, -39.6, -39.0, "glass")
    p.led(150, 1835, "screen", w=100, h=82, y=-39.6)
    p.box(26, COOLER_W - 26, 1716, 1724, -43.0, -41.6, "teal", bevel=0.6)
    p.led(118, 1762, "power", w=5.0, y=-42.0)
    p.led(150, 1762, "status", w=5.0, y=-42.0)
    p.led(182, 1762, "fault", w=5.0, y=-42.0)
    p.handle(COOLER_W - 22.0, 880, 1120, out=62.0, tube=5.0)
    p.cyl(COOLER_W - 22.0, 840, 6.0, -44.0, -41.0, "zinc")
    return p


def _spec(fn, scale=2.0, **extra):
    return dict(build=fn, scale=scale, **extra)


PARTS = {
    "node1u": _spec(node1u), "store2u": _spec(store2u), "dense2u": _spec(dense2u), "gpu4u": _spec(gpu4u),
    "blade10u": _spec(blade10u), "switch1u": _spec(switch1u), "fw1u": _spec(fw1u), "pdu1u": _spec(pdu1u),
    "ups2u": _spec(ups2u), "patch1u": _spec(patch1u), "cable1u": _spec(cable1u), "kvm1u": _spec(kvm1u),
    "blank1u": _spec(blank1u),
    "rack": _spec(rack, scale=1.0, meta={"openX": OPEN_X, "openTop": RACK_H - OPEN_Z - RACK_U * U, "u": U, "units": RACK_U}),
    "cooler": _spec(cooler, scale=1.0, quality=74),
}
