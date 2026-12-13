# SPDX-License-Identifier: MIT
"""Rackrise's cover (2:3) and hero (21:9): filled racks in a dark room, LEDs lit, no text."""
import math
import os

import bpy
from mathutils import Vector

import kit
import parts

# A believable full rack, bottom to top: (part, lowest unit).
STACK = [("ups2u", 1), ("ups2u", 3), ("blade10u", 5), ("gpu4u", 15), ("gpu4u", 19), ("store2u", 23),
         ("store2u", 25), ("dense2u", 27), ("dense2u", 29), ("node1u", 31), ("node1u", 32), ("node1u", 33),
         ("node1u", 34), ("kvm1u", 35), ("cable1u", 36), ("switch1u", 37), ("patch1u", 38), ("fw1u", 39),
         ("switch1u", 40), ("pdu1u", 41), ("blank1u", 42)]
SPARSE = [("ups2u", 1), ("store2u", 3), ("store2u", 5), ("store2u", 7), ("node1u", 9), ("node1u", 10),
          ("node1u", 11), ("blank1u", 12), ("dense2u", 13), ("dense2u", 15), ("gpu4u", 17), ("cable1u", 21),
          ("switch1u", 22), ("patch1u", 23), ("pdu1u", 24)]


def rack_at(x, stack):
    """A rack with its left edge at x mm, filled with `stack`."""
    parts.rack(lit=True).finish((x, 0.0, 0.0))
    for pid, u in stack:
        part = parts.PARTS[pid]["build"](lit=True)
        z = parts.OPEN_Z + (u - 1) * kit.U
        part.box(kit.BODY[0], kit.BODY[1], 0.6, part.h - 0.6, 14.0, 600.0, "black")   # the chassis behind the face
        part.finish((x + parts.OPEN_X, 2.0, z))


def room(width):
    p = kit.Part("room", width, 3000)
    p.box(-6000, width + 6000, -40, 0, -9000, 3000, "floor")
    p.box(-6000, width + 6000, 0, 4000, 1300, 1340, "wall")
    p.finish()


def look(scene, loc, target, lens, res):
    data = bpy.data.cameras.new("cam")
    data.lens = lens
    cam = bpy.data.objects.new("cam", data)
    cam.location = Vector(loc)
    cam.rotation_euler = (Vector(target) - Vector(loc)).to_track_quat("-Z", "Y").to_euler()
    scene.collection.objects.link(cam)
    scene.camera = cam
    scene.render.resolution_x, scene.render.resolution_y = res
    scene.render.resolution_percentage = 100


def area(scene, loc, target, size, energy, colour):
    light = bpy.data.lights.new("area", "AREA")
    light.size, light.energy, light.color = size, energy, colour
    obj = bpy.data.objects.new("area", light)
    obj.location = Vector(loc)
    obj.rotation_euler = (Vector(target) - Vector(loc)).to_track_quat("-Z", "Y").to_euler()
    scene.collection.objects.link(obj)


def materials():
    kit.MATERIALS["floor"] = ((0.03, 0.035, 0.045), 0.0, 0.22)
    kit.MATERIALS["wall"] = ((0.02, 0.025, 0.035), 0.0, 0.8)


def shot(opts, reset, world, name, res, build, cam, lens):
    scene = reset()
    materials()
    build()
    world(scene, colour=(0.05, 0.09, 0.16), strength=0.5)
    area(scene, (cam[1][0] - 0.9, -2.2, 2.9), cam[1], 2.2, 420.0, (0.62, 0.78, 1.0))      # cold key from above
    area(scene, (cam[1][0] + 2.4, -1.4, 0.5), cam[1], 1.2, 120.0, (0.25, 0.55, 1.0))      # blue kick from the side
    look(scene, cam[0], cam[1], lens, res)
    scene.cycles.samples = max(96, opts["samples"] * 2)
    scene.cycles.max_bounces = 6
    scene.render.image_settings.file_format = "JPEG"
    scene.render.image_settings.quality = 86
    scene.render.filepath = os.path.join(opts["out"], name)
    bpy.ops.render.render(write_still=True)
    print("RESULT art %s %dx%d" % (name, res[0], res[1]))


def render(opts, reset, world, sun):
    def one():
        room(600)
        rack_at(0.0, STACK)

    def row():
        room(2700)
        rack_at(0.0, SPARSE)
        rack_at(600.0, STACK)
        parts.cooler(lit=True).finish((1200.0, 0.0, 0.0))
        rack_at(1500.0, STACK[2:])
        rack_at(2100.0, SPARSE)

    shot(opts, reset, world, "cover.jpg", (800, 1200), one, ((-0.72, -3.05, 1.16), (0.31, 0.0, 1.03)), 50)
    shot(opts, reset, world, "hero.jpg", (1680, 720), row, ((0.15, -2.5, 0.95), (1.35, 0.0, 1.05)), 26)
