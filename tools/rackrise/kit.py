# SPDX-License-Identifier: MIT
"""Rackrise modelling kit: small bmesh helpers for front panels of rack hardware.

Frame: millimetres in this API (scaled to metres in the scene), X to the right, Z up, the front surface at
y = 0 facing -Y (the camera). Things that stick out have negative y, recesses positive y. A part's origin is
its lower left front corner.

Geometry is gathered into one mesh per material (`Part.buckets`), so a part with hundreds of holes is still a
handful of objects. Plates that need cut-outs are their own objects with one boolean each.
"""
import math

import bmesh
import bpy
from mathutils import Matrix, Vector

MM = 0.001
U = 44.45            # one rack unit
PANEL = 482.6        # 19 in panel width, ears included
BODY = (21.3, 461.3)  # the chassis between the ears (440 mm)

# name: (base colour, metallic, roughness)
MATERIALS = {
    "black":   ((0.022, 0.023, 0.026), 0.0, 0.42),
    "charcoal": ((0.060, 0.062, 0.068), 0.0, 0.45),
    "grey":    ((0.20, 0.21, 0.22), 0.0, 0.5),
    "silver":  ((0.62, 0.63, 0.64), 0.0, 0.42),
    "steel":   ((0.56, 0.57, 0.59), 1.0, 0.36),
    "zinc":    ((0.38, 0.39, 0.41), 1.0, 0.45),
    "darksteel": ((0.16, 0.16, 0.17), 1.0, 0.42),
    "plastic": ((0.014, 0.014, 0.016), 0.0, 0.6),
    "void":    ((0.003, 0.003, 0.003), 0.0, 1.0),
    "gold":    ((1.0, 0.72, 0.30), 1.0, 0.3),
    "glass":   ((0.010, 0.014, 0.018), 0.0, 0.08),
    "label":   ((0.78, 0.78, 0.74), 0.0, 0.7),
    "teal":    ((0.00, 0.42, 0.40), 0.0, 0.5),
    "orange":  ((0.85, 0.27, 0.03), 0.0, 0.5),
    "blue":    ((0.05, 0.20, 0.62), 0.0, 0.5),
    "red":     ((0.60, 0.04, 0.03), 0.0, 0.5),
    "cream":   ((0.66, 0.63, 0.55), 0.0, 0.55),
    "lens":    ((0.05, 0.06, 0.06), 0.0, 0.15),
}

# LED roles the page knows how to light.
ROLES = ("power", "status", "act", "link", "bay", "fault", "screen")


def material(name):
    mat = bpy.data.materials.get(name)
    if mat:
        return mat
    colour, metallic, rough = MATERIALS[name]
    mat = bpy.data.materials.new(name)
    mat.use_nodes = True
    bsdf = mat.node_tree.nodes["Principled BSDF"]
    bsdf.inputs["Base Color"].default_value = (*colour, 1.0)
    bsdf.inputs["Metallic"].default_value = metallic
    bsdf.inputs["Roughness"].default_value = rough
    return mat


class Part:
    """One piece of hardware, `w` x `h` mm seen from the front."""

    def __init__(self, name, w, h, lit=False):
        self.name, self.w, self.h, self.lit = name, w, h, lit
        self.buckets = {}
        self.objects = []
        self.leds = []

    # -- buckets ---------------------------------------------------------------------------------
    def bm(self, mat):
        if mat not in self.buckets:
            self.buckets[mat] = bmesh.new()
        return self.buckets[mat]

    def box(self, x0, x1, z0, z1, y0, y1, mat, bevel=0.0):
        """An axis-aligned box. `bevel` rounds all its edges by that many mm."""
        bm = self.bm(mat)
        made = bmesh.ops.create_cube(bm, size=1.0)
        verts = made["verts"]
        sx, sy, sz = (x1 - x0), (y1 - y0), (z1 - z0)
        cx, cy, cz = (x0 + x1) / 2, (y0 + y1) / 2, (z0 + z1) / 2
        for v in verts:
            v.co = Vector(((v.co.x * sx + cx) * MM, (v.co.y * sy + cy) * MM, (v.co.z * sz + cz) * MM))
        if bevel > 0:
            edges = list({e for v in verts for e in v.link_edges})
            bmesh.ops.bevel(bm, geom=edges, offset=min(bevel, sx / 2.2, sy / 2.2, sz / 2.2) * MM,
                            segments=2, profile=0.5, affect="EDGES")

    def cyl(self, cx, cz, r, y0, y1, mat, segments=20, smooth=True):
        """A cylinder along Y (a knob, a screw head, a lens)."""
        bm = self.bm(mat)
        made = bmesh.ops.create_cone(bm, cap_ends=True, segments=segments, radius1=r * MM, radius2=r * MM,
                                     depth=abs(y1 - y0) * MM)
        rot = Matrix.Rotation(math.radians(90), 4, "X")
        move = Vector((cx * MM, (y0 + y1) / 2 * MM, cz * MM))
        for v in made["verts"]:
            v.co = rot @ v.co + move
        if smooth:
            for f in {f for v in made["verts"] for f in v.link_faces}:
                if len(f.verts) == 4:
                    f.smooth = True

    def ring(self, cx, cz, r, tube, y, mat, flat=1.0, half=False):
        """A torus standing in the XZ plane (a D-ring, a handle loop). `flat` squashes it in Z."""
        bm = self.bm(mat)
        major, minor = 20, 8
        span = math.pi if half else 2 * math.pi
        rows = major + (1 if half else 0)
        grid = []
        for i in range(rows):
            a = span * i / major
            row = []
            for j in range(minor):
                b = 2 * math.pi * j / minor
                rr = r + tube * math.cos(b)
                row.append(bm.verts.new(((cx + rr * math.cos(a)) * MM, (y + tube * math.sin(b)) * MM,
                                         (cz + rr * math.sin(a) * flat) * MM)))
            grid.append(row)
        for i in range(major):
            a, b = grid[i], grid[(i + 1) % rows]
            if half and i + 1 >= rows:
                break
            for j in range(minor):
                f = bm.faces.new((a[j], a[(j + 1) % minor], b[(j + 1) % minor], b[j]))
                f.smooth = True

    # -- vents -----------------------------------------------------------------------------------
    def hexvent(self, x0, x1, z0, z1, y, pitch=4.6, hole=1.75, depth=1.6, mat="black"):
        """A perforated sheet with hexagonal holes, its front at `y`, over a dark backing.

        Built from hexagonal ring cells that tile the plane, so there is no boolean. The tiling runs a
        little past the rectangle: put it behind a cut in a plate, or frame it.
        """
        bm = self.bm(mat)
        big = pitch / math.sqrt(3)
        dz = pitch * math.sqrt(3) / 2
        rows = int((z1 - z0) / dz) + 2
        cols = int((x1 - x0) / pitch) + 2
        for r in range(rows):
            for c in range(cols):
                cx = x0 + c * pitch + (pitch / 2 if r % 2 else 0)
                cz = z0 + r * dz
                outer, inner, back = [], [], []
                for k in range(6):
                    a = math.radians(60 * k + 30)
                    ca, sa = math.cos(a), math.sin(a)
                    outer.append(bm.verts.new(((cx + big * ca) * MM, y * MM, (cz + big * sa) * MM)))
                    inner.append(bm.verts.new(((cx + hole * ca) * MM, y * MM, (cz + hole * sa) * MM)))
                    back.append(bm.verts.new(((cx + hole * ca) * MM, (y + depth) * MM, (cz + hole * sa) * MM)))
                for k in range(6):
                    n = (k + 1) % 6
                    bm.faces.new((outer[k], outer[n], inner[n], inner[k]))
                    bm.faces.new((inner[k], inner[n], back[n], back[k]))
        self.box(x0 - pitch, x1 + pitch, z0 - pitch, z1 + pitch, y + depth, y + depth + 0.4, "void")

    def slots(self, x0, x1, z0, z1, y, count, bar=1.6, depth=4.0, mat="black", vertical=True):
        """`count` louvre openings between bars standing from `y` to `y + depth`, over a dark backing
        at their foot. Place it so `y + depth` is just in front of the surface it sits on."""
        self.box(x0, x1, z0, z1, y + depth - 0.3, y + depth + 0.1, "void")
        if vertical:
            step = (x1 - x0 - bar) / count
            for i in range(count + 1):
                bx = x0 + i * step
                self.box(bx, bx + bar, z0, z1, y, y + depth, mat)
        else:
            step = (z1 - z0 - bar) / count
            for i in range(count + 1):
                bz = z0 + i * step
                self.box(x0, x1, bz, bz + bar, y, y + depth, mat)

    # -- plates with cut-outs ----------------------------------------------------------------------
    def plate(self, x0, x1, z0, z1, mat, thick=14.0, y=0.0, cuts=(), holes=(), bevel=0.6):
        """A face plate `thick` mm deep with rectangular `cuts` (x0, x1, z0, z1[, depth]) and round
        `holes` (cx, cz, r[, depth]). A cut with no depth goes through."""
        bm = bmesh.new()
        made = bmesh.ops.create_cube(bm, size=1.0)
        for v in made["verts"]:
            v.co = Vector(((v.co.x * (x1 - x0) + (x0 + x1) / 2) * MM, (v.co.y * thick + y + thick / 2) * MM,
                           (v.co.z * (z1 - z0) + (z0 + z1) / 2) * MM))
        if bevel > 0:
            bmesh.ops.bevel(bm, geom=list(bm.edges), offset=bevel * MM, segments=2, profile=0.5, affect="EDGES")
        obj = self._object(bm, self.name + "_plate%d" % len(self.objects), mat)
        if cuts or holes:
            cb = bmesh.new()
            for cut in cuts:
                cx0, cx1, cz0, cz1 = cut[:4]
                d = cut[4] if len(cut) > 4 else thick + 2
                made = bmesh.ops.create_cube(cb, size=1.0)
                for v in made["verts"]:
                    v.co = Vector(((v.co.x * (cx1 - cx0) + (cx0 + cx1) / 2) * MM,
                                   (v.co.y * (d + 1) + y + (d - 1) / 2) * MM,
                                   (v.co.z * (cz1 - cz0) + (cz0 + cz1) / 2) * MM))
            for hole in holes:
                hx, hz, hr = hole[:3]
                d = hole[3] if len(hole) > 3 else thick + 2
                made = bmesh.ops.create_cone(cb, cap_ends=True, segments=20, radius1=hr * MM, radius2=hr * MM,
                                             depth=(d + 1) * MM)
                rot = Matrix.Rotation(math.radians(90), 4, "X")
                move = Vector((hx * MM, (y + (d - 1) / 2) * MM, hz * MM))
                for v in made["verts"]:
                    v.co = rot @ v.co + move
            cutter = self._object(cb, self.name + "_cut", mat, keep=False)
            mod = obj.modifiers.new("cut", "BOOLEAN")
            mod.operation, mod.solver, mod.object = "DIFFERENCE", "EXACT", cutter
            mod.use_self = True              # cutters overlap each other (a jack and its latch notch)
            dg = bpy.context.evaluated_depsgraph_get()
            mesh = bpy.data.meshes.new_from_object(obj.evaluated_get(dg))
            obj.modifiers.clear()
            old = obj.data
            obj.data = mesh
            bpy.data.meshes.remove(old)
            bpy.data.objects.remove(cutter)
        return obj

    def _object(self, bm, name, mat, keep=True):
        mesh = bpy.data.meshes.new(name)
        bm.to_mesh(mesh)
        bm.free()
        mesh.materials.append(material(mat))
        obj = bpy.data.objects.new(name, mesh)
        bpy.context.scene.collection.objects.link(obj)
        if keep:
            self.objects.append(obj)
        return obj

    # -- details ---------------------------------------------------------------------------------
    def led(self, x, z, role, w=2.4, h=None, y=0.0):
        """A small indicator, round when `h` is None. Its place is written to the sprites file."""
        assert role in ROLES, role
        colours = {"power": (0.1, 1.0, 0.25), "status": (0.1, 1.0, 0.25), "act": (0.2, 1.0, 0.3),
                   "link": (0.3, 1.0, 0.2), "bay": (0.15, 0.6, 1.0), "fault": (1.0, 0.55, 0.05),
                   "screen": (0.2, 0.9, 0.8)}
        mat = "lens"
        if self.lit:
            mat = "lit_" + role
            if not bpy.data.materials.get(mat):
                m = bpy.data.materials.new(mat)
                m.use_nodes = True
                bsdf = m.node_tree.nodes["Principled BSDF"]
                bsdf.inputs["Base Color"].default_value = (*colours[role], 1.0)
                bsdf.inputs["Emission Color"].default_value = (*colours[role], 1.0)
                bsdf.inputs["Emission Strength"].default_value = 14.0
        if h is None:
            self.cyl(x, z, w / 2, y - 0.5, y + 1.0, mat, segments=12)
        else:
            self.box(x - w / 2, x + w / 2, z - h / 2, z + h / 2, y - 0.4, y + 1.0, mat, bevel=0.2)
        self.leds.append({"x": x, "z": z, "w": w, "h": h if h is not None else w, "role": role,
                          "round": h is None})

    def screw(self, x, z, r=2.6, y=0.0, mat="zinc"):
        self.cyl(x, z, r, y - 1.2, y, mat, segments=16)
        self.box(x - r * 0.7, x + r * 0.7, z - 0.35, z + 0.35, y - 1.35, y - 1.0, "void")
        self.box(x - 0.35, x + 0.35, z - r * 0.7, z + r * 0.7, y - 1.35, y - 1.0, "void")

    def ears(self, mat="black", holes_mat="void"):
        """The two rack ears with their mounting slots; returns the inner x of each."""
        ew = BODY[0]
        units = max(1, round(self.h / U))
        for side in (0, 1):
            x0 = 0 if side == 0 else self.w - ew
            self.box(x0 + 0.3, x0 + ew - 0.3, 0.5, self.h - 0.5, -1.2, 2.0, mat, bevel=0.5)
            cx = 8.7 if side == 0 else self.w - 8.7
            for u in range(units):
                if units > 2 and 0 < u < units - 1:
                    continue                 # tall gear is screwed at its top and bottom units only
                for dz in (6.35, 38.1):
                    zz = u * U + dz
                    self.box(cx - 5.2, cx + 5.2, zz - 3.4, zz + 3.4, -1.3, -0.6, holes_mat, bevel=1.2)
                    self.cyl(cx, zz, 4.4, -2.6, -1.1, "zinc", segments=16)
                    self.box(cx - 3.0, cx + 3.0, zz - 0.4, zz + 0.4, -2.75, -2.4, "void")
        return ew, self.w - ew

    def rj45(self, x, z, flip=False):
        """An RJ45 jack whose opening is centred on (x, z). Returns the plate cuts it needs."""
        w, h = 11.7, 8.0
        tab = -1 if flip else 1          # the latch notch is on top, or below on a flipped jack
        nz = z + tab * (h / 2 + 0.85)
        cuts = [(x - w / 2, x + w / 2, z - h / 2, z + h / 2, 10.0),
                (x - 3.1, x + 3.1, nz - 1.05, nz + 1.05, 10.0)]
        self.box(x - w / 2 - 0.6, x + w / 2 + 0.6, z - h / 2 - 2.4, z + h / 2 + 2.4, 9.0, 9.6, "void")
        pz = z - tab * (h / 2 - 1.1)
        for i in range(8):
            px = x - 3.57 + i * 1.02
            self.box(px - 0.22, px + 0.22, pz - 0.9, pz + 0.9, 4.0, 9.0, "gold")
        return cuts

    def sfp(self, x, z):
        """An SFP cage opening centred on (x, z)."""
        w, h = 13.9, 8.9
        self.box(x - w / 2 - 0.5, x + w / 2 + 0.5, z - h / 2 - 0.5, z + h / 2 + 0.5, 10.0, 10.5, "void")
        t = 0.8                                  # the cage's folded steel lip around the opening
        self.box(x - w / 2 - t, x + w / 2 + t, z + h / 2, z + h / 2 + t, -0.3, 1.0, "steel")
        self.box(x - w / 2 - t, x + w / 2 + t, z - h / 2 - t, z - h / 2, -0.3, 1.0, "steel")
        self.box(x - w / 2 - t, x - w / 2, z - h / 2, z + h / 2, -0.3, 1.0, "steel")
        self.box(x + w / 2, x + w / 2 + t, z - h / 2, z + h / 2, -0.3, 1.0, "steel")
        self.box(x - w / 2 + 1.2, x + w / 2 - 1.2, z - h / 2 + 0.6, z - h / 2 + 2.2, 3.0, 10.0, "darksteel")
        return [(x - w / 2, x + w / 2, z - h / 2, z + h / 2, 11.0)]

    def usb(self, x, z):
        w, h = 12.5, 5.1
        self.box(x - w / 2, x + w / 2, z - h / 2, z + h / 2, 6.0, 6.5, "void")
        self.box(x - w / 2 + 0.6, x + w / 2 - 0.6, z - 1.9, z - 0.2, 1.5, 6.0, "blue")
        return [(x - w / 2, x + w / 2, z - h / 2, z + h / 2, 7.0)]

    def bay(self, x0, z0, w, h, tab="teal", led_role="bay", vertical=False, y=0.0):
        """A hot-swap drive carrier filling (x0, z0, w, h): vented face, lever, release tab, two LEDs."""
        g = 0.7
        x1, z1 = x0 + w - g, z0 + h - g
        x0, z0 = x0 + g, z0 + g
        self.box(x0, x1, z0, z1, y + 1.2, y + 5.0, "charcoal", bevel=0.4)
        if vertical:
            self.slots(x0 + 2.2, x1 - 2.2, z0 + 16, z1 - 5, y - 0.5, max(3, int((z1 - z0 - 21) / 4.2)), bar=1.2,
                       depth=1.6, mat="black", vertical=False)
            self.box(x0 + 1.4, x1 - 1.4, z0 + 2.0, z0 + 12.5, y - 1.6, y + 1.4, "black", bevel=0.6)
            self.box(x0 + 2.6, x1 - 2.6, z0 + 3.2, z0 + 7.0, y - 2.3, y - 1.4, tab, bevel=0.4)
            self.led(x0 + (x1 - x0) * 0.32, z1 - 2.6, led_role, w=1.7, y=y - 0.2)
            self.led(x0 + (x1 - x0) * 0.68, z1 - 2.6, "act", w=1.7, y=y - 0.2)
        else:
            self.slots(x0 + 16, x1 - 5, z0 + 2.2, z1 - 2.2, y - 0.5, max(3, int((x1 - x0 - 21) / 4.2)), bar=1.2,
                       depth=1.6, mat="black", vertical=True)
            self.box(x0 + 2.0, x0 + 12.5, z0 + 1.4, z1 - 1.4, y - 1.6, y + 1.4, "black", bevel=0.6)
            self.box(x0 + 3.2, x0 + 7.0, z0 + 2.6, z1 - 2.6, y - 2.3, y - 1.4, tab, bevel=0.4)
            self.led(x1 - 2.6, z0 + (z1 - z0) * 0.68, led_role, w=1.7, y=y - 0.2)
            self.led(x1 - 2.6, z0 + (z1 - z0) * 0.32, "act", w=1.7, y=y - 0.2)

    def handle(self, x, z0, z1, mat="darksteel", out=14.0, tube=3.2):
        """A vertical pull handle standing off the front."""
        self.box(x - tube, x + tube, z0, z1, -out, -out + 2 * tube, mat, bevel=1.4)
        for zz in (z0, z1 - 2 * tube):
            self.box(x - tube, x + tube, zz, zz + 2 * tube, -out, 0.5, mat, bevel=1.2)

    # -- finish ----------------------------------------------------------------------------------
    def finish(self, offset=(0.0, 0.0, 0.0)):
        """Turn the buckets into objects, moved by `offset` mm. Returns every object of the part."""
        for mat, bm in list(self.buckets.items()):
            if len(bm.verts):
                self._object(bm, "%s_%s" % (self.name, mat), mat)
            else:
                bm.free()
        self.buckets = {}
        if any(offset):
            move = Vector(offset) * MM
            for obj in self.objects:
                obj.location = move
        return self.objects
